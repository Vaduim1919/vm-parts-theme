<?php
/**
 * VM Parts theme helper: events that feed the vm_parts templates.
 * Registered on install as catalog/view/* /before (after the core theme event).
 * Every method here must return nothing, otherwise OpenCart treats the return value as page output.
 */
class ControllerExtensionModuleVmTheme extends Controller {
	private static $bestsellers = null;
	private static $texts = null;
	private static $menu = null;

	public function index() {
		return '';
	}

	// Page opened over http while the shop's base URL is https: cart/wishlist AJAX
	// would go cross-origin and be blocked by the browser. Send visitors to https.
	private function forceHttps() {
		if ($this->config->get('module_vm_theme_force_https') === '0') {
			return;
		}

		$ssl = (string)$this->config->get('config_ssl');

		if (strpos($ssl, 'https://') !== 0 || $this->isSecure() || headers_sent()) {
			return;
		}

		$method = isset($this->request->server['REQUEST_METHOD']) ? $this->request->server['REQUEST_METHOD'] : 'GET';

		if ($method !== 'GET' && $method !== 'HEAD') {
			return;
		}

		$host = parse_url($ssl, PHP_URL_HOST);
		$port = parse_url($ssl, PHP_URL_PORT);
		$host .= $port ? ':' . $port : '';
		// request->server is HTML-escaped by OpenCart
		$uri = isset($this->request->server['REQUEST_URI']) ? html_entity_decode($this->request->server['REQUEST_URI'], ENT_QUOTES, 'UTF-8') : '/';

		if (!parse_url($ssl, PHP_URL_HOST) || preg_match('/[\r\n]/', $uri)) {
			return;
		}

		header('Location: https://' . $host . $uri, true, 301);
		exit;
	}

	private function isSecure() {
		$s = $this->request->server;

		return (!empty($s['HTTPS']) && strtolower($s['HTTPS']) !== 'off')
			|| (isset($s['SERVER_PORT']) && (int)$s['SERVER_PORT'] === 443)
			|| (!empty($s['HTTP_X_FORWARDED_PROTO']) && strtolower($s['HTTP_X_FORWARDED_PROTO']) === 'https')
			|| (!empty($s['HTTP_X_FORWARDED_SSL']) && strtolower($s['HTTP_X_FORWARDED_SSL']) === 'on')
			|| (!empty($s['HTTP_CF_VISITOR']) && strpos($s['HTTP_CF_VISITOR'], 'https') !== false);
	}

	private function cartCount() {
		$count = (int)$this->cart->countProducts();

		if (!empty($this->session->data['vouchers'])) {
			$count += count($this->session->data['vouchers']);
		}

		return $count;
	}

	// AJAX: number of items in the cart for the mobile bottom bar
	public function count() {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(array('count' => $this->cartCount())));
	}

	private function cartSum() {
		$total = 0;

		foreach ($this->cart->getProducts() as $product) {
			$total += $this->tax->calculate($product['price'], $product['tax_class_id'], $this->config->get('config_tax')) * $product['quantity'];
		}

		if (!empty($this->session->data['vouchers'])) {
			foreach ($this->session->data['vouchers'] as $voucher) {
				$total += $voucher['amount'];
			}
		}

		return $this->currency->format($total, $this->session->data['currency']);
	}

	// AJAX: cart summary and wishlist ids for the add-to-cart popup and the hearts
	public function state() {
		$total = 0;

		foreach ($this->cart->getProducts() as $product) {
			$total += $this->tax->calculate($product['price'], $product['tax_class_id'], $this->config->get('config_tax')) * $product['quantity'];
		}

		if (!empty($this->session->data['vouchers'])) {
			foreach ($this->session->data['vouchers'] as $voucher) {
				$total += $voucher['amount'];
			}
		}

		$wishlist = array();

		if ($this->customer->isLogged()) {
			$this->load->model('account/wishlist');

			foreach ($this->model_account_wishlist->getWishlist() as $row) {
				$wishlist[] = (int)$row['product_id'];
			}
		} elseif (!empty($this->session->data['wishlist']) && is_array($this->session->data['wishlist'])) {
			foreach ($this->session->data['wishlist'] as $id) {
				$wishlist[] = (int)$id;
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(array(
			'count'    => $this->cartCount(),
			'total'    => $this->currency->format($total, $this->session->data['currency']),
			'wishlist' => array_values(array_unique($wishlist)),
			'logged'   => $this->customer->isLogged() ? 1 : 0
		)));
	}

	private function active() {
		if (!$this->config->get('module_vm_theme_status')) {
			return false;
		}

		$dir = ($this->config->get('config_theme') == 'default') ? $this->config->get('theme_default_directory') : $this->config->get('config_theme');

		return $dir == 'vm_parts';
	}

	// --------------------------------------------------------------- the view event

	// Event catalog/controller/*/before (fires for the main route of every request, AJAX included).
	// OpenCart 3 sets its session cookie with plain setcookie(): no HttpOnly or Secure, so a script injected
	// into any page could read the session. Right before headers go out, add the flags. (No SameSite: payment
	// gateways may return the buyer with a cross-site POST.)
	// A car is in the garage and the shopper opens a category: show only parts for that car straight away
	// (the filtered view with "only my car" on). Not when the category has no parts linked to that car
	// (oils, tools...), and not when the shopper switched it off (car=0 in the address).
	private function autoCar($route) {
		static $seen = false;

		if ($seen) {
			return;
		}

		$seen = true;

		if ($route !== 'product/category' || headers_sent() || isset($this->request->get['car']) || !empty($this->request->get['search']) || $this->request->server['REQUEST_METHOD'] !== 'GET') {
			return;
		}

		$path = '';
		$cat_id = $this->categoryId($path);

		if (!$cat_id || !$this->vmTablesExist() || !($g = $this->garage()) || empty($g['model_id'])) {
			return;
		}

		$sel = $this->filterSel();
		$sel['car'] = 1;
		$ck = 'vm_autocar.' . $cat_id . '.' . md5($this->carCond($g)) . '.' . (int)$this->config->get('config_store_id');
		$n = $this->vmCacheGet($ck, 1800);

		if (!is_int($n)) {
			$n = (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . DB_PREFIX . "product` p WHERE " . $this->filterWhere($cat_id, $sel))->row['n'];
			$this->vmCacheSet($ck, $n);
		}

		if ($n > 0) {
			$this->response->redirect(str_replace('&amp;', '&', $this->filterUrl($path, $sel)));
		}
	}

	public function secure(&$route = '', &$args = array()) {
		static $done = false;

		$this->autoCar($route);

		if ($done || headers_sent() || !function_exists('header_register_callback')) {
			return;
		}

		$done = true;
		$name = (string)$this->config->get('session_name');
		$name = $name !== '' ? $name : 'OCSESSID';
		$https = $this->isSecure();

		header_register_callback(function () use ($name, $https) {
			$cookies = array();

			foreach (headers_list() as $h) {
				if (stripos($h, 'Set-Cookie:') === 0) {
					$cookies[] = $h;
				}
			}

			if (!$cookies) {
				return;
			}

			header_remove('Set-Cookie');

			foreach ($cookies as $h) {
				$value = trim(substr($h, 11));

				if (stripos($value, $name . '=') === 0 || stripos($value, 'PHPSESSID=') === 0) {
					if (stripos($value, 'httponly') === false) {
						$value .= '; HttpOnly';
					}

					if ($https && !preg_match('/;\s*secure\b/i', $value)) {
						$value .= '; Secure';
					}
				}

				header('Set-Cookie: ' . $value, false);
			}
		});
	}

	public function view(&$route, &$data, &$code) {
		if (!$this->active()) {
			return;
		}

		$this->fallbackTemplate($route);

		if (!is_array($data)) {
			return;
		}

		$data['vm_t'] = $this->texts();
		$data['vm'] = $this->settings();

		if (preg_match('#(^|/)account/simple(register|edit|address)$#', $route) || preg_match('#(^|/)checkout/simplecheckout$#', $route)) {
			$this->simpleFix($route, $data, $code);
		}

		if ($route === 'product/search' && !self::$searchDone) {
			$this->searchByOe($data);
		}

		if (isset($data['products']) && is_array($data['products']) && $data['products']) {
			$data['products'] = $this->enrichProducts($data['products']);
		}

		switch ($route) {
			case 'common/header':
				$data['vm_noindex'] = $this->noindex();
				$this->headSeo($data);
				$this->forceHttps();
				$data['vm_home'] = $this->url->link('common/home');
				$data['vm_vin_url'] = $this->url->link('extension/module/vm_theme/vin');
				$data['vm_cart_link'] = $this->url->link('checkout/cart');
				$data['vm_cart_count'] = $this->cartCount();
				$this->carBar($data);
				$t = $this->texts();
				$data['vm_js'] = json_encode(self::decodeAll(array(
					'added'    => $t['text_pop_added'],
					'incart'   => $t['text_pop_incart'],
					'cont'     => $t['text_pop_continue'],
					'checkout' => $t['text_pop_checkout'],
					's_all'    => $t['text_s_all'],
					's_none'   => $t['text_s_none'],
					's_buy'    => $t['text_buy'],
					'qty'      => $t['text_pop_qty'],
					'fav_add'  => $t['text_fav_added'],
					'fav_has'  => $t['text_fav_has'],
					'fav_open' => $t['text_fav_open'],
					'fav_login'=> $t['text_fav_login'],
					'cart'     => $this->url->link('checkout/cart'),
					'checkout_url' => $this->url->link('checkout/checkout', '', true),
					'wishlist' => $this->url->link('account/wishlist', '', true),
					'login'    => $this->url->link('account/login', '', true)
				)), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
				$this->header($data);
				break;
			case 'common/cart':
				$data['vm_cart_count'] = $this->cartCount();
				$data['vm_cart_sum'] = $this->cartSum();
				break;
			case 'common/search':
				$data['vm_search_cats'] = $this->menu();
				$data['vm_search_cat'] = isset($this->request->get['category_id']) ? (int)$this->request->get['category_id'] : 0;
				break;
			case 'account/account':
				$this->accountPage($data);
				break;
			case 'common/home':
				$data['vm_menu'] = $this->menu();
				$data['vm_garage'] = $this->garage();
				$data['vm_carbar_html'] = ($this->vmTablesExist() && $this->carMakesData()) ? $this->carBarHtml(false) : '';
				$this->homeSections($data);
				break;
			case 'product/category':
				if (empty($data['vm_car_page']) && !isset($data['vm_filters']) && isset($this->request->get['path'])) {
					$fpath = '';
					$fcat = $this->categoryId($fpath);

					if ($fcat && !empty($data['products'])) {
						$data['vm_filters'] = $this->filterPanel($fcat, $fpath, $this->filterSel());
						$data['column_left'] = '';
					}
				}

				if (empty($data['vm_car_page'])) {
					$data['vm_garage'] = $this->garage();
					$path = isset($this->request->get['path']) ? explode('_', (string)$this->request->get['path']) : array();
					$cid = (int)end($path);

					if ($data['vm_garage'] && $cid) {
						$data['vm_garage_cat'] = $data['vm_garage']['href'] . '&cat=' . $cid;
					}
				}
				break;
			case 'common/footer':
				$data['vm_menu'] = $this->menu();

				$data['telephone'] = $this->config->get('config_telephone');
				$data['vm_address'] = nl2br($this->config->get('config_address'));
				$data['vm_open'] = nl2br($this->config->get('config_open'));
				$data['vm_name'] = $this->config->get('config_name');
				// AUTO.RIA terms: a followable link to the project wherever its reference is used
				$data['vm_ria'] = $this->vmTablesExist() && $this->riaReady();
				break;
			case 'product/product':
				$this->productPage($data);
				break;
			case 'information/information':
			case 'information/contact':
				$this->infoPages($data);
				break;
		}
	}

	// Templates that exist neither in vm_parts nor in default (modules of the previous theme,
	// e.g. a blog or newsletter block) are taken from the previous theme instead of failing.
	// Simple pages pull their header/footer with {% include simple_header %}. Stock OpenCart 3.0.4 renders templates
	// from a single string (ArrayLoader), so the include only works with Simple's "twig fix" modification. Without it the
	// page dies with "Could not load template". Inline the header/footer into the template code instead.
	private function simpleFix($route, &$data, &$code) {
		$read = function ($rel) {
			$rel = ltrim((string)$rel, '/');

			if (strpos($rel, DIR_TEMPLATE) === 0) {
				$rel = substr($rel, strlen(DIR_TEMPLATE));
			}

			$rel = preg_replace('/\.twig$/', '', $rel);

			foreach (array(DIR_MODIFICATION . 'catalog/view/theme/' . $rel . '.twig', DIR_TEMPLATE . $rel . '.twig') as $f) {
				if (is_file($f)) {
					return file_get_contents($f);
				}
			}

			return null;
		};

		$name = preg_replace('#^.*?(account|checkout)/#', '$1/', $route);
		$main = null;

		if ($code) {
			$main = $code;
		} else {
			foreach (array((strpos($route, '/template/') !== false ? $route : ''), 'vm_parts/template/' . $name, 'default/template/' . $name) as $try) {
				if ($try !== '' && ($main = $read($try)) !== null) {
					break;
				}
			}
		}

		if ($main === null || !preg_match('/\{%-?\s*include\s+simple_(header|footer)/', $main)) {
			return;
		}

		$parts = array();

		foreach (array('header', 'footer') as $k) {
			$src = null;

			foreach (array(isset($data['simple_' . $k]) ? $data['simple_' . $k] : '', 'vm_parts/template/common/simple_' . $k, 'default/template/common/simple_' . $k) as $try) {
				if ($try !== '' && ($src = $read($try)) !== null) {
					break;
				}
			}

			if ($src === null) {
				$this->log->write('VM Parts / Simple ' . $name . ': simple_' . $k . '.twig not found');

				return;
			}

			$parts[$k] = $src;
		}

		$code = preg_replace_callback('/\{%-?\s*include\s+simple_(header|footer)\s*-?%\}/', function ($m) use ($parts) {
			return $parts[$m[1]];
		}, $main);
	}

	private function version() {
		$f = DIR_TEMPLATE . 'vm_parts/VERSION';

		return is_file($f) ? trim(file_get_contents($f)) : '?';
	}

	private function fallbackTemplate($route) {
		if (is_file(DIR_TEMPLATE . 'vm_parts/template/' . $route . '.twig') || is_file(DIR_TEMPLATE . 'default/template/' . $route . '.twig')) {
			return;
		}

		$fallback = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$this->config->get('module_vm_theme_fallback'));

		if ($fallback && is_file(DIR_TEMPLATE . $fallback . '/template/' . $route . '.twig')) {
			$this->config->set('template_directory', $fallback . '/template/');
		}
	}

	private function texts() {
		if (self::$texts === null) {
			$_ = array();

			$en = DIR_LANGUAGE . 'en-gb/extension/module/vm_theme.php';

			if (is_file($en)) {
				include($en);
			}

			$file = DIR_LANGUAGE . basename((string)$this->config->get('config_language')) . '/extension/module/vm_theme.php';

			if (is_file($file)) {
				include($file);
			}

			// edits made in the theme settings (tab "Texts"), per language
			$over = $this->config->get('module_vm_theme_texts');
			$code = basename((string)$this->config->get('config_language'));

			if (is_array($over) && !empty($over[$code]) && is_array($over[$code])) {
				foreach ($over[$code] as $k => $v) {
					if (is_string($v) && trim($v) !== '' && isset($_[$k])) {
						$_[$k] = $v;
					}
				}
			}

			self::$texts = $_;
		}

		return self::$texts;
	}

	private function settings() {
		$benefits = array();

		foreach (preg_split('/\r\n|\r|\n/', (string)html_entity_decode((string)$this->config->get('module_vm_theme_benefits'), ENT_QUOTES, 'UTF-8')) as $line) {
			$parts = array_map('trim', explode('|', $line, 2));

			if ($parts[0] !== '') {
				$benefits[] = array('title' => $parts[0], 'text' => isset($parts[1]) ? $parts[1] : '');
			}
		}

		$viber = preg_replace('/[^0-9]/', '', (string)$this->config->get('module_vm_theme_viber'));
		$telegram = trim((string)$this->config->get('module_vm_theme_telegram'));

		if ($telegram && strpos($telegram, 'http') !== 0) {
			$telegram = 'https://t.me/' . ltrim($telegram, '@');
		}

		$phone = (string)$this->config->get('config_telephone');

		return array(
			'phone'      => $phone,
			'phone_href' => 'tel:' . preg_replace('/[^0-9\+]/', '', $phone),
			'phone2'     => (string)$this->config->get('module_vm_theme_phone2'),
			'phone2_href'=> 'tel:' . preg_replace('/[^0-9\+]/', '', (string)$this->config->get('module_vm_theme_phone2')),
			'viber'      => $viber ? 'viber://chat?number=%2B' . $viber : '',
			'telegram'   => $telegram,
			'instagram'  => (string)$this->config->get('module_vm_theme_instagram'),
			'facebook'   => (string)$this->config->get('module_vm_theme_facebook'),
			'hours'      => $this->hoursLine(),
			'sched'      => $this->schedule(),
			'benefits'   => $benefits,
			'head_code'  => html_entity_decode((string)$this->config->get('module_vm_theme_head_code'), ENT_QUOTES, 'UTF-8'),
			'body_code'  => html_entity_decode((string)$this->config->get('module_vm_theme_body_code'), ENT_QUOTES, 'UTF-8'),
			'year'       => date('Y'),
			// cache-busting for the stylesheet after theme updates
			'version'    => is_file(DIR_TEMPLATE . 'vm_parts/VERSION') ? trim(file_get_contents(DIR_TEMPLATE . 'vm_parts/VERSION')) : '1'
		);
	}

	// weekly schedule from the theme settings; [] when not filled in
	private function schedule() {
		static $out = null;

		if ($out !== null) {
			return $out;
		}

		$raw = $this->config->get('module_vm_theme_schedule');
		$out = array();

		if (!is_array($raw)) {
			return $out;
		}

		$t = $this->texts();
		$any = false;
		$tz = new DateTimeZone('Europe/Kiev');
		$now = new DateTime('now', $tz);
		$dow = (int)$now->format('N') - 1; // 0 = Monday
		$min = (int)$now->format('G') * 60 + (int)$now->format('i');
		$toMin = function ($hm) {
			return preg_match('/^(\d{1,2}):(\d{2})$/', trim((string)$hm), $m) ? (int)$m[1] * 60 + (int)$m[2] : -1;
		};

		for ($d = 0; $d < 7; $d++) {
			$r = isset($raw[$d]) && is_array($raw[$d]) ? $raw[$d] : array();
			$off = !empty($r['off']);
			$from = isset($r['from']) ? trim($r['from']) : '';
			$to = isset($r['to']) ? trim($r['to']) : '';
			$valid = !$off && $toMin($from) >= 0 && $toMin($to) > $toMin($from);

			if ($off || $valid) {
				$any = true;
			}

			$out[] = array('day' => $t['text_day_' . $d], 'short' => $t['text_dshort_' . $d], 'open' => $valid, 'from' => $from, 'to' => $to, 'today' => $d == $dow,
				'text' => $valid ? $from . ' – ' . $to : $t['text_sched_off']);
		}

		if (!$any) {
			return $out = array();
		}

		// status now
		$today = $out[$dow];
		$status = array('open' => false, 'text' => '');

		if ($today['open'] && $min >= $toMin($today['from']) && $min < $toMin($today['to'])) {
			$status = array('open' => true, 'text' => sprintf($t['text_sched_open'], $today['to']));
		} else {
			for ($i = 0; $i < 7; $i++) {
				$d = ($dow + $i) % 7;

				if ($out[$d]['open'] && ($i > 0 || $min < $toMin($out[$d]['from']))) {
					$when = $i == 0 ? $t['text_sched_today'] : ($i == 1 ? $t['text_sched_tomorrow'] : $out[$d]['day']);
					$status = array('open' => false, 'text' => sprintf($t['text_sched_closed'], mb_strtolower($when, 'UTF-8'), $out[$d]['from']));
					break;
				}
			}

			if ($status['text'] === '') {
				$status['text'] = $t['text_sched_closed0'];
			}
		}

		$out = array('days' => $out, 'status' => $status);

		return $out;
	}

	// "Пн–Пт 09:00–18:00, Сб 09:00–14:00" from the schedule, or the free-text setting
	private function hoursLine() {
		$text = trim((string)$this->config->get('module_vm_theme_hours'));
		$s = $this->schedule();

		if ($text !== '' || !$s) {
			return $text;
		}

		$parts = array();
		$days = $s['days'];

		for ($i = 0; $i < 7; $i++) {
			if (!$days[$i]['open']) {
				continue;
			}

			$j = $i;

			while ($j + 1 < 7 && $days[$j + 1]['open'] && $days[$j + 1]['text'] === $days[$i]['text']) {
				$j++;
			}

			$parts[] = $days[$i]['short'] . ($j > $i ? '–' . $days[$j]['short'] : '') . ' ' . str_replace(' – ', '–', $days[$i]['text']);
			$i = $j;
		}

		return implode(', ', $parts);
	}

	private function header(&$data) {
		$data['vm_menu'] = $this->menu();
		$data['vm_route'] = isset($this->request->get['route']) ? (string)$this->request->get['route'] : 'common/home';
		$data['vm_is_home'] = ($data['vm_route'] == 'common/home' || $data['vm_route'] == '');
		$data['vm_route_class'] = 'vm-r-' . trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($data['vm_route'])), '-');

		// jQuery file differs between OpenCart 3.0.2/3.0.3 (2.1.1) and 3.0.4 (3.7.x)
		$jquery = 'catalog/view/javascript/jquery/jquery-2.1.1.min.js';

		foreach (array('jquery-3.7.1.min.js', 'jquery-3.7.0.min.js', 'jquery-2.1.1.min.js') as $file) {
			if (is_file(DIR_APPLICATION . 'view/javascript/jquery/' . $file)) {
				$jquery = 'catalog/view/javascript/jquery/' . $file;
				break;
			}
		}

		$data['vm_jquery'] = $jquery;

		$this->load->model('catalog/information');

		$data['vm_infos'] = array();

		foreach ($this->model_catalog_information->getInformations() as $info) {
			if ($info['bottom']) {
				$data['vm_infos'][] = array('title' => $info['title'], 'href' => $this->url->link('information/information', 'information_id=' . $info['information_id']));
			}
		}

		$data['vm_contact'] = $this->url->link('information/contact');
		$data['vm_special'] = $this->url->link('product/special');
	}

	private function infoPages(&$data) {
		$this->load->model('catalog/information');

		$current = isset($this->request->get['information_id']) ? (int)$this->request->get['information_id'] : 0;

		$data['vm_infos'] = array();

		foreach ($this->model_catalog_information->getInformations() as $info) {
			if ($info['bottom']) {
				$data['vm_infos'][] = array(
					'title'  => $info['title'],
					'href'   => $this->url->link('information/information', 'information_id=' . $info['information_id']),
					'active' => (int)$info['information_id'] === $current
				);
			}
		}

		$data['vm_contact'] = $this->url->link('information/contact');
	}

	// All top-level categories (no "top" flag needed) with their children
	private function menu() {
		if (self::$menu !== null) {
			return self::$menu;
		}

		$this->load->model('catalog/category');
		$this->load->model('tool/image');

		$menu = array();

		foreach ($this->model_catalog_category->getCategories(0) as $category) {
			$children = array();

			foreach ($this->model_catalog_category->getCategories($category['category_id']) as $child) {
				$children[] = array('name' => $child['name'], 'href' => $this->url->link('product/category', 'path=' . $category['category_id'] . '_' . $child['category_id']));
			}

			$menu[] = array(
				'id'       => (int)$category['category_id'],
				'name'     => $category['name'],
				'href'     => $this->url->link('product/category', 'path=' . $category['category_id']),
				'image'    => $category['image'] ? $this->model_tool_image->resize($category['image'], 160, 120) : '',
				'icon'     => self::catIcon($category['name']),
				'children' => $children
			);
		}

		return self::$menu = $menu;
	}

	// --------------------------------------------------------------- products

	private function hitIds() {
		if (self::$bestsellers === null) {
			self::$bestsellers = array();

			$this->load->model('catalog/product');

			foreach ((array)$this->model_catalog_product->getBestSellerProducts(20) as $p) {
				if (isset($p['product_id'])) {
					self::$bestsellers[(int)$p['product_id']] = true;
				}
			}
		}

		return self::$bestsellers;
	}

	// warehouses from the V&M Catalog module: own warehouse + supplier's other warehouses
	private function warehouseStock($ids) {
		static $has = null;

		if ($has === null) {
			$has = (bool)$this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . 'vm_catalog_item') . "'")->num_rows;
		}

		$out = array();
		$ids = array_filter(array_map('intval', $ids));

		if (!$has || !$ids) {
			return $out;
		}

		$q = $this->db->query("SELECT product_id, SUM(local_qty) AS l, SUM(remote_qty) AS r FROM `" . DB_PREFIX . "vm_catalog_item` WHERE product_id IN (" . implode(',', $ids) . ") GROUP BY product_id");

		foreach ($q->rows as $row) {
			$out[(int)$row['product_id']] = array((int)$row['l'], (int)$row['r']);
		}

		return $out;
	}

	private function warehouseLines($l, $r) {
		$t = $this->texts();
		$local = trim((string)$this->config->get('module_vm_catalog_site_local'));
		$remote = trim((string)$this->config->get('module_vm_catalog_site_remote'));
		$days = (int)$this->config->get('module_vm_catalog_days');
		$days = $days > 0 ? $days : 1;
		$lines = array();

		if ($l > 0) {
			$lines[] = array('class' => 'in', 'text' => ($local !== '' ? $local : $t['text_wh_local']), 'note' => sprintf($t['text_wh_qty'], $l >= 10 ? '10+' : $l));
		}

		if ($r > 0) {
			$lines[] = array('class' => 'wait', 'text' => ($remote !== '' ? $remote : $t['text_wh_remote']), 'note' => sprintf($t['text_wh_qty'], $r >= 10 ? '10+' : $r) . ', ' . sprintf($days == 1 ? $t['text_wh_day'] : $t['text_wh_days'], $days));
		}

		return $lines;
	}

	private function vmTablesExist() {
		static $exists = null;

		if ($exists === null) {
			$query = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . 'vm_product_vehicle') . "'");
			$exists = (bool)$query->num_rows;
		}

		return $exists;
	}

	private function selectedCar() {
		return $this->garage();
	}

	private function enrichProducts($products) {
		$ids = array();

		foreach ($products as $p) {
			if (is_array($p) && isset($p['product_id'])) {
				$ids[] = (int)$p['product_id'];
			}
		}

		if (!$ids) {
			return $products;
		}

		$in = implode(',', array_unique($ids));
		$lang = (int)$this->config->get('config_language_id');
		$group = (int)$this->config->get('config_customer_group_id');
		$new_days = (int)$this->config->get('module_vm_theme_new_days');

		if ($new_days < 1) {
			$new_days = 30;
		}

		$rows = array();

		$query = $this->db->query("SELECT p.product_id, p.model, p.quantity, p.minimum, p.price, p.date_added, ss.name AS stock_status,
			(SELECT ps.price FROM `" . DB_PREFIX . "product_special` ps WHERE ps.product_id = p.product_id AND ps.customer_group_id = '" . $group . "' AND ((ps.date_start = '0000-00-00' OR ps.date_start < NOW()) AND (ps.date_end = '0000-00-00' OR ps.date_end > NOW())) ORDER BY ps.priority ASC, ps.price ASC LIMIT 1) AS special
			FROM `" . DB_PREFIX . "product` p LEFT JOIN `" . DB_PREFIX . "stock_status` ss ON (ss.stock_status_id = p.stock_status_id AND ss.language_id = '" . $lang . "')
			WHERE p.product_id IN (" . $in . ")");

		foreach ($query->rows as $row) {
			$rows[(int)$row['product_id']] = $row;
		}

		$fits = array();
		$car = $this->selectedCar();

		if ($car && $this->vmTablesExist()) {

			$query = $this->db->query("SELECT pv.product_id, pv.year_from, pv.year_to, md.name AS model, mk.name AS make FROM `" . DB_PREFIX . "vm_product_vehicle` pv
				LEFT JOIN `" . DB_PREFIX . "vm_model` md ON (md.model_id = pv.model_id)
				LEFT JOIN `" . DB_PREFIX . "vm_make` mk ON (mk.make_id = md.make_id)
				WHERE " . $this->carCond($car) . " AND pv.product_id IN (" . $in . ")");

			foreach ($query->rows as $row) {
				$years = $row['year_from'] ? ' ' . $row['year_from'] . '–' . ($row['year_to'] ? $row['year_to'] : $this->texts()['text_now']) : '';
				$fits[(int)$row['product_id']] = self::prettyName($row['make']) . ' ' . self::prettyName($row['model']) . $years;
			}
		}

		$hits = $this->hitIds();
		$t = $this->texts();
		$wh = $this->warehouseStock(array_keys($rows));

		foreach ($products as $k => $p) {
			if (!is_array($p) || !isset($p['product_id'])) {
				continue;
			}

			$id = (int)$p['product_id'];

			if (!isset($rows[$id])) {
				continue;
			}

			$r = $rows[$id];

			$in_stock = (int)$r['quantity'] > 0;

			$products[$k]['vm_model'] = $r['model'];
			$products[$k]['vm_stock'] = $in_stock ? $t['text_in_stock'] : ($r['stock_status'] ? $r['stock_status'] : $t['text_out_stock']);
			$products[$k]['vm_stock_class'] = $in_stock ? 'in' : 'wait';
			$products[$k]['vm_stock_lines'] = array();

			// module lists (latest/featured/bestseller) don't pass "minimum": cart.add('id', '') adds 0 pcs
			if (empty($products[$k]['minimum']) || (int)$products[$k]['minimum'] < 1) {
				$products[$k]['minimum'] = isset($rows[$id]['minimum']) && (int)$rows[$id]['minimum'] > 0 ? (int)$rows[$id]['minimum'] : 1;
			}

			if (isset($wh[$id]) && ($wh[$id][0] > 0 || $wh[$id][1] > 0)) {
				$lines = $this->warehouseLines($wh[$id][0], $wh[$id][1]);
				$products[$k]['vm_stock_lines'] = $lines;
				$products[$k]['vm_stock'] = $lines[0]['text'] . ($lines[0]['class'] === 'wait' ? ' · ' . $lines[0]['note'] : '');
				$products[$k]['vm_stock_class'] = $lines[0]['class'];
			}
			$products[$k]['vm_new'] = (strtotime($r['date_added']) > time() - $new_days * 86400);
			$products[$k]['vm_hit'] = isset($hits[$id]);
			$products[$k]['vm_discount'] = '';

			if ($r['special'] !== null && (float)$r['price'] > 0 && (float)$r['special'] < (float)$r['price']) {
				$products[$k]['vm_discount'] = '-' . round((1 - (float)$r['special'] / (float)$r['price']) * 100) . '%';
			}

			$products[$k]['vm_fit'] = isset($fits[$id]) ? $fits[$id] : '';
		}

		return $products;
	}


	// Own file cache. OpenCart's Cache\File truncates the file before writing, so a page reading it at the same
	// moment gets "fread(): Length parameter must be greater than 0". Here a file is written to a temp name and
	// renamed into place (atomic), and lives outside the cache.* pattern OpenCart scans on every request.
	private function vmCacheFile($key) {
		$key = preg_replace('/[^A-Za-z0-9._-]/', '', (string)$key);

		return DIR_CACHE . 'vm_theme/' . substr(md5($key), 0, 2) . '/' . $key . '.json';
	}

	private function vmCacheGet($key, $ttl = 3600) {
		$file = $this->vmCacheFile($key);
		$time = @filemtime($file);

		if (!$time || $time < time() - $ttl) {
			return false;
		}

		$raw = @file_get_contents($file);

		return ($raw === false || $raw === '') ? false : json_decode($raw, true);
	}

	private function vmCacheSet($key, $value) {
		$file = $this->vmCacheFile($key);
		$dir = dirname($file);

		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			return;
		}

		$tmp = $dir . '/.' . basename($file) . '.' . getmypid() . '.' . mt_rand(1000, 9999);

		if (@file_put_contents($tmp, json_encode($value)) !== false) {
			if (!@rename($tmp, $file)) {
				@unlink($tmp);
			}
		}

		// now and then drop files older than a day so the folder does not grow forever
		if (mt_rand(1, 500) === 1) {
			foreach ((array)glob(DIR_CACHE . 'vm_theme/' . substr(md5((string)mt_rand()), 0, 2) . '/*') as $old) {
				if (is_file($old) && filemtime($old) < time() - 86400) {
					@unlink($old);
				}
			}
		}
	}

	private function hasTable($name) {
		static $cache = array();

		if (!isset($cache[$name])) {
			$cache[$name] = (bool)$this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . $name) . "'")->num_rows;
		}

		return $cache[$name];
	}

	private static function partKey($s) {
		return mb_substr(mb_strtoupper(preg_replace('/[^\p{L}\p{N}]+/u', '', (string)$s), 'UTF-8'), 0, 64, 'UTF-8');
	}

	// product cards in the same shape as OpenCart's category/search controllers build them
	private function cards($ids) {
		$this->load->model('catalog/product');
		$this->load->model('tool/image');
		$theme = $this->config->get('config_theme');
		$w = (int)$this->config->get('theme_' . $theme . '_image_product_width') ?: 228;
		$h = (int)$this->config->get('theme_' . $theme . '_image_product_height') ?: 228;
		$out = array();

		foreach ($ids as $id) {
			$p = $this->model_catalog_product->getProduct((int)$id);

			if (!$p) {
				continue;
			}

			$tax = $this->config->get('config_tax');
			$price = ($this->customer->isLogged() || !$this->config->get('config_customer_price')) ? $this->currency->format($this->tax->calculate($p['price'], $p['tax_class_id'], $tax), $this->session->data['currency']) : false;
			$special = ((float)$p['special']) ? $this->currency->format($this->tax->calculate($p['special'], $p['tax_class_id'], $tax), $this->session->data['currency']) : false;

			$out[] = array(
				'product_id'  => $p['product_id'],
				'thumb'       => $this->model_tool_image->resize($p['image'] ? $p['image'] : 'placeholder.png', $w, $h),
				'name'        => $p['name'],
				'description' => '',
				'price'       => $price,
				'special'     => $special,
				'tax'         => false,
				'minimum'     => $p['minimum'] > 0 ? $p['minimum'] : 1,
				'rating'      => $p['rating'],
				'href'        => $this->url->link('product/product', 'product_id=' . $p['product_id'])
			);
		}

		return $out;
	}

	// "0 986 479 B15", "GHP9-33-25XA": find products by OE / cross numbers from BM Parts
	private function searchByOe(&$data) {
		$term = isset($this->request->get['search']) ? $this->request->get['search'] : (isset($this->request->get['tag']) ? $this->request->get['tag'] : '');
		$key = self::partKey(html_entity_decode($term, ENT_QUOTES, 'UTF-8'));

		if (mb_strlen($key, 'UTF-8') < 4 || !$this->hasTable('vm_catalog_oe')) {
			return;
		}

		$have = array();

		foreach ((array)(isset($data['products']) ? $data['products'] : array()) as $p) {
			$have[(int)$p['product_id']] = true;
		}

		$ids = array();
		$q = $this->db->query("SELECT DISTINCT o.product_id FROM `" . DB_PREFIX . "vm_catalog_oe` o JOIN `" . DB_PREFIX . "product` p ON (p.product_id = o.product_id AND p.status = 1) WHERE o.oe_key = '" . $this->db->escape($key) . "' LIMIT 40");

		foreach ($q->rows as $r) {
			if (!isset($have[(int)$r['product_id']])) {
				$ids[] = (int)$r['product_id'];
			}
		}

		if ($ids) {
			$data['products'] = array_merge(isset($data['products']) && is_array($data['products']) ? $data['products'] : array(), $this->cards($ids));
			$data['vm_oe_found'] = count($ids);
		}
	}

	// vehicles from BM: [{brand, models:[{model, engines:[...]}]}] -> makes/models/engines for the 3-column tab
	private function compatTree($json) {
		$cars = json_decode((string)$json, true);
		$tree = array();

		if (!is_array($cars)) {
			return $tree;
		}

		$str = function ($v) {
			if (is_array($v)) {
				foreach (array('name', 'title', 'model', 'engine', 'value') as $k) {
					if (isset($v[$k]) && is_scalar($v[$k]) && trim((string)$v[$k]) !== '') {
						$main = trim((string)$v[$k]);
						$more = array();

						foreach (array('years', 'year', 'period', 'power', 'kw', 'hp', 'volume', 'fuel', 'code', 'engine_code') as $x) {
							if ($x !== $k && isset($v[$x]) && is_scalar($v[$x]) && trim((string)$v[$x]) !== '') {
								$more[] = trim((string)$v[$x]);
							}
						}

						return $main . ($more ? ' · ' . implode(' · ', $more) : '');
					}
				}

				return implode(' ', array_filter(array_map(function ($x) { return is_scalar($x) ? (string)$x : ''; }, $v)));
			}

			return trim((string)$v);
		};

		foreach ($cars as $car) {
			if (!is_array($car)) {
				continue;
			}

			$make = $str(isset($car['brand']) ? $car['brand'] : (isset($car['name']) ? $car['name'] : ''));

			if ($make === '') {
				continue;
			}

			$models = array();

			foreach ((isset($car['models']) && is_array($car['models']) ? $car['models'] : array()) as $m) {
				$name = $str(is_array($m) && isset($m['model']) ? $m['model'] : $m);
				$engines = array();

				foreach ((is_array($m) && isset($m['engines']) && is_array($m['engines']) ? $m['engines'] : array()) as $e) {
					$e = $str($e);

					if ($e !== '') {
						$engines[] = $e;
					}
				}

				if ($name !== '') {
					$models[] = array('name' => $name, 'engines' => array_values(array_unique($engines)));
				}
			}

			$tree[] = array('name' => $make, 'models' => $models);
		}

		usort($tree, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });

		return $tree;
	}

	// Cross-references, both directions, only what can be sold now (own stock or supplier stock):
	//  1) analogs BM lists for this product;  2) products whose BM analog list contains this product;
	//  3) products sharing an OE number (same parts group when both groups are known);
	//  4) original parts whose article is one of our OE numbers;  5) aftermarket parts listing our article as OE.
	private function crosses($id, $node, $model) {
		$out = array('ids' => array(), 'via' => array(), 'more' => 0, 'min' => null);
		$id = (int)$id;
		$cache_key = 'vm_cross3.' . $id . '.' . (int)$this->config->get('config_store_id');
		$hit = $this->vmCacheGet($cache_key);

		if (is_array($hit) && isset($hit['ids'])) {
			return $hit;
		}

		if (!$this->hasTable('vm_catalog_item')) {
			return $out;
		}

		$p = DB_PREFIX;
		$self = $this->db->query("SELECT art_key, brand_key FROM `{$p}vm_catalog_item` WHERE product_id = '" . $id . "' LIMIT 1")->row;
		$art = $self ? (string)$self['art_key'] : self::partKey($model);
		$brand = $self ? (string)$self['brand_key'] : '';
		$found = array(); // product_id => via text key (first, most reliable source wins)
		$add = function ($rows, $via) use (&$found, $id) {
			foreach ($rows as $r) {
				$pid = (int)$r['product_id'];

				if ($pid && $pid !== $id && !isset($found[$pid])) {
					$found[$pid] = $via;
				}
			}
		};
		$has_an = $this->hasTable('vm_catalog_analog');
		$has_oe = $this->hasTable('vm_catalog_oe');

		if ($has_an) {
			// same article + same brand; article alone only when it is long enough to be unambiguous
			$add($this->db->query("SELECT DISTINCT i.product_id FROM `{$p}vm_catalog_analog` a
				JOIN `{$p}vm_catalog_item` i ON (i.art_key = a.art_key AND (i.brand_key = a.brand_key OR CHAR_LENGTH(a.art_key) >= 7))
				WHERE a.product_id = '" . $id . "' LIMIT 300")->rows, 'text_an_via_cross');

			if (strlen($art) >= 3) {
				$add($this->db->query("SELECT DISTINCT a.product_id FROM `{$p}vm_catalog_analog` a
					WHERE a.art_key = '" . $this->db->escape($art) . "'" . ($brand !== '' && strlen($art) < 7 ? " AND a.brand_key = '" . $this->db->escape($brand) . "'" : '') . " LIMIT 300")->rows, 'text_an_via_cross');
			}
		}

		if ($has_oe) {
			$oe = array();

			foreach ($this->db->query("SELECT oe_key FROM `{$p}vm_catalog_oe` WHERE product_id = '" . $id . "' AND CHAR_LENGTH(oe_key) >= 5 LIMIT 300")->rows as $r) {
				$oe[$r['oe_key']] = "'" . $this->db->escape($r['oe_key']) . "'";
			}

			// a number shared by a huge number of products is junk (generic code, wrong feed), not a cross
			if ($oe) {
				foreach ($this->db->query("SELECT oe_key FROM `{$p}vm_catalog_oe` WHERE oe_key IN (" . implode(',', $oe) . ") GROUP BY oe_key HAVING COUNT(*) > 80")->rows as $r) {
					unset($oe[$r['oe_key']]);
				}
			}

			if ($oe) {
				$in = implode(',', $oe);
				$same_node = '';

				if ($node !== '' && $this->hasTable('vm_catalog_enrich')) {
					$same_node = " AND (e.node IS NULL OR e.node = '' OR e.node = '" . $this->db->escape($node) . "')";
				}

				$add($this->db->query("SELECT DISTINCT o.product_id FROM `{$p}vm_catalog_oe` o" . ($same_node ? " LEFT JOIN `{$p}vm_catalog_enrich` e ON (e.product_id = o.product_id)" : '') . "
					WHERE o.oe_key IN (" . $in . ") AND o.product_id <> '" . $id . "'" . $same_node . " LIMIT 300")->rows, 'text_an_via_oe');
				$add($this->db->query("SELECT DISTINCT i.product_id FROM `{$p}vm_catalog_item` i WHERE i.art_key IN (" . $in . ") LIMIT 100")->rows, 'text_an_via_orig');
			}

			if (strlen($art) >= 5) {
				$rows = $this->db->query("SELECT DISTINCT o.product_id FROM `{$p}vm_catalog_oe` o WHERE o.oe_key = '" . $this->db->escape($art) . "' LIMIT 81")->rows;

				if (count($rows) <= 80) {
					$add($rows, 'text_an_via_oe');
				}
			}
		}

		$found = $this->crossSameType($id, $found);

		if ($found) {
			$in = implode(',', array_keys($found));
			// sellable now: own stock first, then supplier stock; cheaper first
			$rows = $this->db->query("SELECT p.product_id, p.quantity, p.price,
					(SELECT COALESCE(MAX(i.remote_qty), 0) FROM `{$p}vm_catalog_item` i WHERE i.product_id = p.product_id AND i.price_in > 0) AS remote,
					(SELECT ps.price FROM `{$p}product_special` ps WHERE ps.product_id = p.product_id AND ps.customer_group_id = '" . (int)$this->config->get('config_customer_group_id') . "' AND ((ps.date_start = '0000-00-00' OR ps.date_start < NOW()) AND (ps.date_end = '0000-00-00' OR ps.date_end > NOW())) ORDER BY ps.priority ASC, ps.price ASC LIMIT 1) AS special
				FROM `{$p}product` p
				JOIN `{$p}product_to_store` s ON (s.product_id = p.product_id AND s.store_id = '" . (int)$this->config->get('config_store_id') . "')
				WHERE p.product_id IN (" . $in . ") AND p.status = 1 AND p.price > 0")->rows;
			$sell = array();

			foreach ($rows as $r) {
				$local = (int)$r['quantity'] > 0;

				if ($local || (int)$r['remote'] > 0) {
					$price = $r['special'] !== null && (float)$r['special'] > 0 ? (float)$r['special'] : (float)$r['price'];
					$sell[] = array((int)$r['product_id'], $local ? 0 : 1, $price);
				}
			}

			usort($sell, function ($a, $b) {
				return $a[1] !== $b[1] ? $a[1] - $b[1] : ($a[2] == $b[2] ? 0 : ($a[2] < $b[2] ? -1 : 1));
			});

			foreach (array_slice($sell, 0, 30) as $r) {
				$out['ids'][] = $r[0];
				$out['via'][$r[0]] = $found[$r[0]];
				$out['min'] = $out['min'] === null ? $r[2] : min($out['min'], $r[2]);
			}

			$out['more'] = max(0, count($sell) - count($out['ids']));
		}

		$this->vmCacheSet($cache_key, $out);

		return $out;
	}

	// OE numbers are shared across part types (a filter and a sensor can list the same engine code), so an
	// OE-based match must be the same kind of part: same supplier node when both are known, otherwise a shared
	// subcategory or the same leading word of the name ("Фільтр…", "Датчик…"). Supplier cross lists stay as they are.
	private function crossSameType($id, $found) {
		$check = array();

		foreach ($found as $pid => $via) {
			if ($via !== 'text_an_via_cross') {
				$check[] = (int)$pid;
			}
		}

		if (!$check) {
			return $found;
		}

		$p = DB_PREFIX;
		$all = array_merge(array((int)$id), $check);
		$in = implode(',', $all);
		$info = array();
		$lang = (int)$this->config->get('config_language_id');

		foreach ($this->db->query("SELECT product_id, name FROM `{$p}product_description` WHERE product_id IN (" . $in . ") AND language_id = '" . $lang . "'")->rows as $r) {
			$w = preg_split('/[^\p{L}]+/u', mb_strtolower(html_entity_decode($r['name'], ENT_QUOTES, 'UTF-8'), 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY);
			$info[(int)$r['product_id']] = array('w' => $w ? mb_substr($w[0], 0, 5, 'UTF-8') : '', 'n' => '', 'c' => array());
		}

		if ($this->hasTable('vm_catalog_enrich')) {
			foreach ($this->db->query("SELECT product_id, node FROM `{$p}vm_catalog_enrich` WHERE product_id IN (" . $in . ") AND node <> ''")->rows as $r) {
				if (isset($info[(int)$r['product_id']])) {
					$info[(int)$r['product_id']]['n'] = (string)$r['node'];
				}
			}
		}

		foreach ($this->db->query("SELECT p2c.product_id, p2c.category_id FROM `{$p}product_to_category` p2c JOIN `{$p}category` c ON (c.category_id = p2c.category_id AND c.parent_id > 0) WHERE p2c.product_id IN (" . $in . ")")->rows as $r) {
			if (isset($info[(int)$r['product_id']])) {
				$info[(int)$r['product_id']]['c'][(int)$r['category_id']] = true;
			}
		}

		if (!isset($info[(int)$id])) {
			return $found;
		}

		$me = $info[(int)$id];

		foreach ($check as $pid) {
			$o = isset($info[$pid]) ? $info[$pid] : null;
			$ok = false;

			if ($o) {
				// same supplier node, a shared subcategory or the same leading word: any one is enough
				$ok = ($me['n'] !== '' && $me['n'] === $o['n'])
					|| ($me['c'] && array_intersect_key($me['c'], $o['c']))
					|| ($me['w'] !== '' && $me['w'] === $o['w']);
			}

			if (!$ok) {
				unset($found[$pid]);
			}
		}

		return $found;
	}

	private function productExtras(&$data) {
		$id = (int)$data['product_id'];
		$t = $this->texts();
		$data['vm_compat'] = array();
		$data['vm_oe'] = array();
		$data['vm_analogs'] = array();
		$data['vm_analogs_more'] = 0;
		$data['vm_chars'] = array();
		$extra = array();
		$node = '';

		if ($this->hasTable('vm_catalog_enrich')) {
			$e = $this->db->query("SELECT * FROM `" . DB_PREFIX . "vm_catalog_enrich` WHERE product_id = '" . $id . "' AND status = 1")->row;

			if ($e) {
				$data['vm_compat'] = $this->compatTree($e['cars_json']);
				$extra = isset($e['extra_json']) ? (array)json_decode($e['extra_json'], true) : array();
				$node = (string)$e['node'];
			}
		}

		if ($this->hasTable('vm_catalog_oe')) {
			foreach ($this->db->query("SELECT oe FROM `" . DB_PREFIX . "vm_catalog_oe` WHERE product_id = '" . $id . "' ORDER BY oe LIMIT 600")->rows as $r) {
				$data['vm_oe'][] = array('oe' => $r['oe'], 'href' => $this->url->link('product/search', 'search=' . urlencode($r['oe'])));
			}
		}

		$cross = $this->crosses($id, $node, isset($data['model']) ? $data['model'] : '');

		if ($cross['ids']) {
			$cards = $this->enrichProducts($this->cards($cross['ids']));

			foreach ($cards as $k => $c) {
				$cards[$k]['vm_via'] = isset($cross['via'][(int)$c['product_id']]) ? $t[$cross['via'][(int)$c['product_id']]] : '';
			}

			$data['vm_analogs'] = $cards;
		}

		$data['vm_analogs_more'] = $cross['more'];
		$data['vm_an_alert'] = false;

		if ($data['vm_analogs']) {
			$q = $this->db->query("SELECT quantity FROM `" . DB_PREFIX . "product` WHERE product_id = '" . $id . "'")->row;
			$remote = $this->hasTable('vm_catalog_item') ? (int)$this->db->query("SELECT COALESCE(MAX(remote_qty), 0) AS n FROM `" . DB_PREFIX . "vm_catalog_item` WHERE product_id = '" . $id . "' AND price_in > 0")->row['n'] : 0;
			$data['vm_an_alert'] = $q && (int)$q['quantity'] <= 0 && $remote <= 0;
		}
		$data['vm_analogs_min'] = $cross['min'] !== null ? $this->currency->format($this->tax->calculate($cross['min'], 0, $this->config->get('config_tax')), $this->session->data['currency']) : '';

		// characteristics: shop data + supplier data
		$p = $data;
		$chars = array();

		if (!empty($p['manufacturer'])) {
			$chars[] = array($t['text_ch_brand'], $p['manufacturer']);
		}

		if (!empty($p['model'])) {
			$chars[] = array($t['text_ch_article'], $p['model']);
		}

		if ($node !== '') {
			$chars[] = array($t['text_ch_group'], mb_convert_case(mb_strtolower(str_replace('/', ' / ', $node), 'UTF-8'), MB_CASE_TITLE, 'UTF-8'));
		}

		if (!empty($extra['weight'])) {
			$chars[] = array($t['text_ch_weight'], rtrim(rtrim(number_format((float)$extra['weight'], 3, '.', ''), '0'), '.') . ' ' . $t['text_ch_kg']);
		}

		if (!empty($extra['barcodes'])) {
			$chars[] = array($t['text_ch_barcode'], implode(', ', (array)$extra['barcodes']));
		}

		if (!empty($extra['multiplicity']) && (int)$extra['multiplicity'] > 1) {
			$chars[] = array($t['text_ch_mult'], sprintf($t['text_ch_mult_v'], (int)$extra['multiplicity']));
		}

		if ($data['vm_compat']) {
			$models = 0;

			foreach ($data['vm_compat'] as $mk) {
				$models += count($mk['models']);
			}

			$chars[] = array($t['text_ch_cars'], sprintf($t['text_ch_cars_v'], count($data['vm_compat']), $models));
		}

		if ($data['vm_oe']) {
			$chars[] = array($t['text_ch_oe'], count($data['vm_oe']));
		}

		$data['vm_chars'] = $chars;
		$data['vm_images_all'] = array();

		if (!empty($data['popup'])) {
			$data['vm_images_all'][] = array('popup' => $data['popup'], 'thumb' => $data['thumb']);
		}

		foreach ((array)(isset($data['images']) ? $data['images'] : array()) as $img) {
			$data['vm_images_all'][] = $img;
		}
	}

	private function productPage(&$data) {
		if (empty($data['product_id'])) {
			return;
		}

		$one = $this->enrichProducts(array(array('product_id' => (int)$data['product_id'])));
		$data['vm_product'] = $one[0];

		$data['vm_fits'] = array();

		if ($this->vmTablesExist()) {
			$query = $this->db->query("SELECT mk.name AS make, md.name AS model, pv.year_from, pv.year_to FROM `" . DB_PREFIX . "vm_product_vehicle` pv
				LEFT JOIN `" . DB_PREFIX . "vm_model` md ON (md.model_id = pv.model_id)
				LEFT JOIN `" . DB_PREFIX . "vm_make` mk ON (mk.make_id = md.make_id)
				WHERE pv.product_id = '" . (int)$data['product_id'] . "' ORDER BY mk.name, md.name");

			foreach ($query->rows as $row) {
				$data['vm_fits'][] = array(
					'make'  => self::prettyName($row['make']),
					'model' => self::prettyName($row['model']),
					'years' => $row['year_from'] ? $row['year_from'] . '–' . ($row['year_to'] ? $row['year_to'] : $this->texts()['text_now']) : $this->texts()['text_all_years']
				);
			}
		}

		$this->productExtras($data);
		$this->productLd($data);

		// the visitor's car is known, the product has a fitment list, and the car is not in it
		$data['vm_nofit'] = '';
		$garage = $this->garage();

		if ($garage && empty($data['vm_product']['vm_fit']) && ($data['vm_fits'] || !empty($data['vm_compat']))) {
			$data['vm_nofit'] = $garage['label'];
		}

		$data['vm_garage'] = $garage;
	}

	// =============================================================== live search (1.5.1)
	// article prefix (supplier price keys) + OE numbers + name words; up to 8 products
	public function suggest() {
		$q = isset($this->request->get['q']) ? trim(html_entity_decode((string)$this->request->get['q'], ENT_QUOTES, 'UTF-8')) : '';
		$out = array('items' => array(), 'all' => '');

		if (mb_strlen($q) < 2 || mb_strlen($q) > 64) {
			return $this->jsonOut($out);
		}

		$p = DB_PREFIX;
		$lang = (int)$this->config->get('config_language_id');
		$store = (int)$this->config->get('config_store_id');
		$key = preg_match('/\d/u', $q) ? self::searchKey($q) : mb_substr(mb_strtoupper(preg_replace('/[\s\-\.\/\\\\]+/u', '', $q), 'UTF-8'), 0, 64, 'UTF-8');
		$ids = array();
		$why = array();
		$active = " AND p.status = '1' AND p.date_available <= NOW() AND p.product_id IN (SELECT p2s.product_id FROM `{$p}product_to_store` p2s WHERE p2s.store_id = '" . $store . "')";

		if ($key !== '' && mb_strlen($key) >= 2) {
			// exact article first, then article prefix
			if ($this->hasTable('vm_catalog_item')) {
				foreach ($this->db->query("SELECT i.product_id, i.art_key = '" . $this->db->escape($key) . "' AS exact FROM `{$p}vm_catalog_item` i INNER JOIN `{$p}product` p ON (p.product_id = i.product_id)
					WHERE i.art_key LIKE '" . $this->db->escape(addcslashes($key, '%_\\')) . "%'" . $active . " ORDER BY exact DESC, p.quantity > 0 DESC, LENGTH(i.art_key) ASC LIMIT 8")->rows as $r) {
					$ids[(int)$r['product_id']] = true;
				}
			}

			if (count($ids) < 8) {
				foreach ($this->db->query("SELECT p.product_id FROM `{$p}product` p WHERE (p.model LIKE '" . $this->db->escape(addcslashes($q, '%_\\')) . "%' OR p.sku = '" . $this->db->escape($q) . "')" . $active . " ORDER BY p.quantity > 0 DESC LIMIT 8")->rows as $r) {
					$ids[(int)$r['product_id']] = true;
				}
			}

			if (count($ids) < 8 && mb_strlen($key) >= 4 && $this->hasTable('vm_catalog_oe')) {
				foreach ($this->db->query("SELECT o.product_id, o.oe FROM `{$p}vm_catalog_oe` o INNER JOIN `{$p}product` p ON (p.product_id = o.product_id) WHERE o.oe_key LIKE '" . $this->db->escape(addcslashes($key, '%_\\')) . "%'" . $active . " ORDER BY p.quantity > 0 DESC LIMIT 8")->rows as $r) {
					if (!isset($ids[(int)$r['product_id']])) {
						$ids[(int)$r['product_id']] = true;
						$why[(int)$r['product_id']] = 'OE ' . $r['oe'];
					}
				}
			}
		}

		// words in the name: every word must match
		if (count($ids) < 8 && preg_match('/\p{L}{2,}/u', $q)) {
			$words = array_slice(array_filter(preg_split('/\s+/u', $q), function ($w) {
				return mb_strlen($w) >= 2;
			}), 0, 5);

			if ($words) {
				foreach ($this->db->query("SELECT p.product_id FROM `{$p}product_description` pd INNER JOIN `{$p}product` p ON (p.product_id = pd.product_id)
					LEFT JOIN `{$p}manufacturer` m ON (m.manufacturer_id = p.manufacturer_id)
					WHERE pd.language_id = '" . $lang . "' AND " . $this->wordCond($words) . $active . " ORDER BY p.quantity > 0 DESC, (p.image <> '') DESC LIMIT " . (8 - count($ids)))->rows as $r) {
					$ids[(int)$r['product_id']] = true;
				}
			}
		}

		$ids = array_slice(array_keys($ids), 0, 8);

		if ($ids) {
			$this->load->model('tool/image');
			$cards = $this->enrichProducts($this->cards($ids));

			foreach ($cards as $c) {
				$img = $this->db->query("SELECT image FROM `{$p}product` WHERE product_id = '" . (int)$c['product_id'] . "'")->row;
				$out['items'][] = array(
					'name'  => html_entity_decode($c['name'], ENT_QUOTES, 'UTF-8'),
					'code'  => isset($c['vm_model']) ? $c['vm_model'] : '',
					'price' => $c['special'] ? $c['special'] : $c['price'],
					'stock' => isset($c['vm_stock']) ? $c['vm_stock'] : '',
					'cls'   => isset($c['vm_stock_class']) ? $c['vm_stock_class'] : '',
					'why'   => isset($why[(int)$c['product_id']]) ? $why[(int)$c['product_id']] : '',
					'img'   => $this->model_tool_image->resize(!empty($img['image']) ? $img['image'] : 'placeholder.png', 60, 60),
					'href'  => html_entity_decode($c['href'], ENT_QUOTES, 'UTF-8'),
					'id'    => (int)$c['product_id'],
					'min'   => isset($c['minimum']) ? (int)$c['minimum'] : 1
				);
			}
		}

		$out['all'] = html_entity_decode($this->url->link('product/search', 'search=' . urlencode($q)), ENT_QUOTES, 'UTF-8');
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($out, JSON_UNESCAPED_UNICODE));
	}

	// =============================================================== category filters (1.5.0)
	// The native category page shows the filter panel; applying filters opens route vm_theme/catalog,
	// which lists the same category with the conditions applied.

	private function filterSel() {
		$g = $this->request->get;
		$sel = array('mf' => array(), 'st' => array(), 'pmin' => '', 'pmax' => '', 'car' => 0, 'a' => array());

		if (!empty($g['mf'])) {
			$sel['mf'] = array_values(array_filter(array_map('intval', explode(',', (string)$g['mf']))));
		}

		if (!empty($g['st'])) {
			$sel['st'] = array_values(array_intersect(explode(',', (string)$g['st']), array('in', 'wait')));
		}

		foreach (array('pmin', 'pmax') as $k) {
			if (isset($g[$k]) && $g[$k] !== '' && is_numeric($g[$k])) {
				$sel[$k] = max(0, (float)$g[$k]);
			}
		}

		$sel['car'] = !empty($g['car']) ? 1 : 0;

		if (!empty($g['a']) && is_array($g['a'])) {
			foreach ($g['a'] as $aid => $vals) {
				$vals = array_values(array_filter(array_map(function ($v) {
					return mb_substr(trim(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8')), 0, 128);
				}, explode('|', (string)$vals)), 'strlen'));

				if ((int)$aid > 0 && $vals) {
					$sel['a'][(int)$aid] = array_slice($vals, 0, 20);
				}
			}
		}

		return $sel;
	}

	private function filterActive($sel) {
		return $sel['mf'] || $sel['st'] || $sel['pmin'] !== '' || $sel['pmax'] !== '' || $sel['car'] || $sel['a'];
	}

	// SQL conditions on alias p; $skip = group to leave out (for facet counts)
	private function catIds($cat_id) {
		static $memo = array();
		$cat_id = (int)$cat_id;
		$store = (int)$this->config->get('config_store_id');

		if (!isset($memo[$cat_id])) {
			$ids = array();

			foreach ($this->db->query("SELECT DISTINCT p2c.product_id FROM `" . DB_PREFIX . "category_path` cp
				STRAIGHT_JOIN `" . DB_PREFIX . "product_to_category` p2c ON (p2c.category_id = cp.category_id)
				STRAIGHT_JOIN `" . DB_PREFIX . "product_to_store` p2s ON (p2s.product_id = p2c.product_id AND p2s.store_id = '" . $store . "')
				WHERE cp.path_id = '" . $cat_id . "'")->rows as $r) {
				$ids[] = (int)$r['product_id'];
			}

			$memo[$cat_id] = $ids ? implode(',', $ids) : '0';
		}

		return $memo[$cat_id];
	}

	private function filterWhere($cat_id, $sel, $skip = '') {
		$p = DB_PREFIX;
		$w = array(
			"p.status = '1'",
			"p.date_available <= NOW()",
			// the category's products (store included) as a plain id list: the optimizer drives every facet query from
			// the primary key instead of scanning all products and all category links (8x faster on big categories)
			"p.product_id IN (" . $this->catIds($cat_id) . ")"
		);

		if ($skip !== 'mf' && $sel['mf']) {
			$w[] = "p.manufacturer_id IN (" . implode(',', array_map('intval', $sel['mf'])) . ")";
		}

		if ($skip !== 'st' && count($sel['st']) == 1) {
			$w[] = $sel['st'][0] === 'in' ? "p.quantity > 0" : "p.quantity <= 0";
		}

		if ($skip !== 'price') {
			if ($sel['pmin'] !== '') {
				$w[] = "p.price >= '" . (float)$sel['pmin'] . "'";
			}

			if ($sel['pmax'] !== '') {
				$w[] = "p.price <= '" . (float)$sel['pmax'] . "'";
			}
		}

		if ($skip !== 'car' && $sel['car'] && ($g = $this->garage())) {
			$w[] = "p.product_id IN (SELECT pv.product_id FROM `{$p}vm_product_vehicle` pv WHERE " . $this->carCond($g) . ")";
		}

		if ($skip !== 'a') {
			foreach ($sel['a'] as $aid => $vals) {
				$in = implode(',', array_map(function ($v) {
					return "'" . $this->db->escape($v) . "'";
				}, $vals));
				$w[] = "p.product_id IN (SELECT pa.product_id FROM `{$p}product_attribute` pa WHERE pa.attribute_id = '" . (int)$aid . "' AND pa.language_id = '" . (int)$this->config->get('config_language_id') . "' AND pa.text IN (" . $in . "))";
			}
		}

		return implode(' AND ', $w);
	}

	private function filterUrl($cat_path, $sel, $drop = array()) {
		$q = array('path' => $cat_path);

		if ($sel['mf']) {
			$q['mf'] = implode(',', $sel['mf']);
		}

		if ($sel['st']) {
			$q['st'] = implode(',', $sel['st']);
		}

		foreach (array('pmin', 'pmax') as $k) {
			if ($sel[$k] !== '') {
				$q[$k] = $sel[$k];
			}
		}

		if ($sel['car']) {
			$q['car'] = 1;
		} elseif ($this->garage()) {
			$q['car'] = 0; // switched off on purpose: do not apply the garage car again
		}

		foreach ($sel['a'] as $aid => $vals) {
			$q['a[' . $aid . ']'] = implode('|', $vals);
		}

		foreach ($drop as $k) {
			unset($q[$k]);
		}

		$has = count(array_diff_key($q, array('car' => 1))) > 1 || !empty($q['car']);
		$args = array();

		foreach ($q as $k => $v) {
			$args[] = str_replace(array('%5B', '%5D'), array('[', ']'), rawurlencode($k)) . '=' . rawurlencode($v);
		}

		return $this->url->link($has ? 'extension/module/vm_theme/catalog' : 'product/category', implode('&', $args));
	}

	// facet data for the panel
	private function filterPanel($cat_id, $cat_path, $sel) {
		$p = DB_PREFIX;
		$t = $this->texts();
		$lang = (int)$this->config->get('config_language_id');
		$active = $this->filterActive($sel);
		$ckey = 'vm_filter.' . (int)$cat_id . '.' . $lang . '.' . (int)$this->config->get('config_store_id');
		$cached = $active ? null : $this->vmCacheGet($ckey);

		if (!is_array($cached)) {
			$f = array();

			$r = $this->db->query("SELECT MIN(p.price) AS mn, MAX(p.price) AS mx, COUNT(*) AS n FROM `{$p}product` p WHERE " . $this->filterWhere($cat_id, $sel, 'price'))->row;
			$f['price'] = array('min' => floor((float)$r['mn']), 'max' => ceil((float)$r['mx']), 'n' => (int)$r['n']);

			$r = $this->db->query("SELECT SUM(p.quantity > 0) AS i, SUM(p.quantity <= 0) AS w FROM `{$p}product` p WHERE " . $this->filterWhere($cat_id, $sel, 'st'))->row;
			$f['stock'] = array('in' => (int)$r['i'], 'wait' => (int)$r['w']);

			$f['mf'] = $this->db->query("SELECT m.manufacturer_id AS id, m.name, COUNT(*) AS n FROM `{$p}product` p INNER JOIN `{$p}manufacturer` m ON (m.manufacturer_id = p.manufacturer_id)
				WHERE " . $this->filterWhere($cat_id, $sel, 'mf') . " GROUP BY m.manufacturer_id ORDER BY n DESC LIMIT 300")->rows;

			// attributes with at least two values in this selection
			$rows = $this->db->query("SELECT pa.attribute_id AS aid, ad.name AS aname, pa.text AS val, COUNT(*) AS n FROM `{$p}product_attribute` pa
				INNER JOIN `{$p}product` p ON (p.product_id = pa.product_id)
				INNER JOIN `{$p}attribute_description` ad ON (ad.attribute_id = pa.attribute_id AND ad.language_id = '" . $lang . "')
				WHERE pa.language_id = '" . $lang . "' AND pa.text <> '' AND " . $this->filterWhere($cat_id, $sel, 'a') . "
				GROUP BY pa.attribute_id, pa.text ORDER BY n DESC LIMIT 2000")->rows;
			$attrs = array();

			foreach ($rows as $row) {
				$aid = (int)$row['aid'];

				if (!isset($attrs[$aid])) {
					$attrs[$aid] = array('id' => $aid, 'name' => $row['aname'], 'cover' => 0, 'values' => array());
				}

				$attrs[$aid]['cover'] += (int)$row['n'];
				$attrs[$aid]['values'][] = array('v' => html_entity_decode($row['val'], ENT_QUOTES, 'UTF-8'), 'n' => (int)$row['n']);
			}

			$attrs = array_filter($attrs, function ($a) {
				return count($a['values']) >= 2 && count($a['values']) <= 150;
			});
			uasort($attrs, function ($a, $b) {
				return $b['cover'] - $a['cover'];
			});
			$f['attrs'] = array_slice(array_values($attrs), 0, 12);

			if ($this->garage()) {
				$f['car'] = (int)$this->db->query("SELECT COUNT(*) AS n FROM `{$p}product` p WHERE " . $this->filterWhere($cat_id, array_merge($sel, array('car' => 1)), ''))->row['n'];
			}

			$cached = $f;

			if (!$active) {
				$this->vmCacheSet($ckey, $f);
			}
		}

		$f = $cached;
		$panel = array('action' => html_entity_decode($this->url->link('extension/module/vm_theme/catalog'), ENT_QUOTES, 'UTF-8'), 'path' => $cat_path, 'groups' => array(), 'chips' => array(), 'active' => $active, 'count' => 0);
		$panel['reset'] = $this->url->link('product/category', 'path=' . $cat_path);
		$panel['price'] = $f['price'] + array('from' => $sel['pmin'] !== '' ? $sel['pmin'] : '', 'to' => $sel['pmax'] !== '' ? $sel['pmax'] : '');

		if ($sel['pmin'] !== '' || $sel['pmax'] !== '') {
			$panel['chips'][] = array('text' => $t['text_f_price'] . ': ' . ($sel['pmin'] !== '' ? $sel['pmin'] : $f['price']['min']) . '–' . ($sel['pmax'] !== '' ? $sel['pmax'] : $f['price']['max']), 'href' => $this->filterUrl($cat_path, array_merge($sel, array('pmin' => '', 'pmax' => ''))));
		}

		$garage = $this->garage();

		if ($garage && !empty($f['car'])) {
			$panel['car'] = array('label' => $garage['label'], 'n' => $f['car'], 'on' => $sel['car']);

			if ($sel['car']) {
				$panel['chips'][] = array('text' => $garage['label'], 'href' => $this->filterUrl($cat_path, array_merge($sel, array('car' => 0))));
			}
		}

		$opts = array();

		foreach (array('in' => $t['text_f_in'], 'wait' => $t['text_f_wait']) as $k => $label) {
			if ($f['stock'][$k] > 0 || in_array($k, $sel['st'], true)) {
				$on = in_array($k, $sel['st'], true);
				$opts[] = array('name' => 'st', 'value' => $k, 'label' => $label, 'n' => $f['stock'][$k], 'on' => $on);

				if ($on) {
					$panel['chips'][] = array('text' => $label, 'href' => $this->filterUrl($cat_path, array_merge($sel, array('st' => array_values(array_diff($sel['st'], array($k)))))));
				}
			}
		}

		if (count($opts) > 1 || $sel['st']) {
			$panel['groups'][] = array('key' => 'st', 'title' => $t['text_f_stock'], 'opts' => $opts, 'search' => false);
		}

		$opts = array();

		foreach ($f['mf'] as $m) {
			$on = in_array((int)$m['id'], $sel['mf'], true);
			$opts[] = array('name' => 'mf', 'value' => (int)$m['id'], 'label' => html_entity_decode($m['name'], ENT_QUOTES, 'UTF-8'), 'n' => (int)$m['n'], 'on' => $on);

			if ($on) {
				$panel['chips'][] = array('text' => html_entity_decode($m['name'], ENT_QUOTES, 'UTF-8'), 'href' => $this->filterUrl($cat_path, array_merge($sel, array('mf' => array_values(array_diff($sel['mf'], array((int)$m['id'])))))));
			}
		}

		if (count($opts) > 1 || $sel['mf']) {
			usort($opts, function ($a, $b) {
				return ($b['on'] - $a['on']) ? $b['on'] - $a['on'] : $b['n'] - $a['n'];
			});
			$panel['groups'][] = array('key' => 'mf', 'title' => $t['text_f_brand'], 'opts' => $opts, 'search' => count($opts) > 10);
		}

		foreach ($f['attrs'] as $a) {
			$opts = array();
			$chosen = isset($sel['a'][$a['id']]) ? $sel['a'][$a['id']] : array();

			foreach ($a['values'] as $v) {
				$on = in_array($v['v'], $chosen, true);
				$opts[] = array('name' => 'a[' . $a['id'] . ']', 'value' => $v['v'], 'label' => $v['v'], 'n' => $v['n'], 'on' => $on);

				if ($on) {
					$rest = $sel['a'];
					$rest[$a['id']] = array_values(array_diff($chosen, array($v['v'])));

					if (!$rest[$a['id']]) {
						unset($rest[$a['id']]);
					}

					$panel['chips'][] = array('text' => $a['name'] . ': ' . $v['v'], 'href' => $this->filterUrl($cat_path, array_merge($sel, array('a' => $rest))));
				}
			}

			usort($opts, function ($x, $y) {
				return ($y['on'] - $x['on']) ? $y['on'] - $x['on'] : $y['n'] - $x['n'];
			});
			$panel['groups'][] = array('key' => 'a' . $a['id'], 'attr' => $a['id'], 'title' => $a['name'], 'opts' => $opts, 'search' => count($opts) > 10);
		}

		$panel['count'] = count($panel['chips']);

		return $panel;
	}

	private function categoryId(&$path) {
		$parts = isset($this->request->get['path']) ? array_filter(array_map('intval', explode('_', (string)$this->request->get['path']))) : array();
		$path = implode('_', $parts);

		return $parts ? (int)end($parts) : 0;
	}

	// filtered listing of a category
	public function catalog() {
		$path = '';
		$cat_id = $this->categoryId($path);
		$this->load->model('catalog/category');
		$category = $cat_id ? $this->model_catalog_category->getCategory($cat_id) : array();

		if (!$category) {
			$this->response->redirect($this->url->link('common/home'));

			return;
		}

		$sel = $this->filterSel();

		if (!$this->filterActive($sel)) {
			$this->response->redirect(str_replace('&amp;', '&', $this->url->link('product/category', 'path=' . $path . ($this->garage() ? '&car=0' : ''))));

			return;
		}

		$this->load->language('product/category');
		$this->load->model('catalog/product');
		$this->load->model('tool/image');

		$t = $this->texts();
		$theme = $this->config->get('config_theme');
		$p = DB_PREFIX;
		$where = $this->filterWhere($cat_id, $sel);

		$sort = isset($this->request->get['sort']) ? (string)$this->request->get['sort'] : 'p.sort_order';
		$order = (isset($this->request->get['order']) && strtoupper($this->request->get['order']) === 'DESC') ? 'DESC' : 'ASC';
		$page = isset($this->request->get['page']) ? max(1, (int)$this->request->get['page']) : 1;
		$limit = isset($this->request->get['limit']) ? min(100, max(1, (int)$this->request->get['limit'])) : 0;

		if (!$limit) {
			$limit = (int)$this->config->get('theme_' . $theme . '_product_limit');
			$limit = $limit > 0 ? $limit : 24;
		}

		$sorts = array('p.sort_order' => 'p.sort_order', 'pd.name' => 'LCASE(pd.name)', 'p.price' => 'p.price', 'p.date_added' => 'p.date_added');
		$sort_sql = isset($sorts[$sort]) ? $sorts[$sort] : 'p.sort_order';

		$total = (int)$this->db->query("SELECT COUNT(*) AS total FROM `{$p}product` p WHERE " . $where)->row['total'];
		$ids = array();

		foreach ($this->db->query("SELECT p.product_id FROM `{$p}product` p LEFT JOIN `{$p}product_description` pd ON (pd.product_id = p.product_id AND pd.language_id = '" . (int)$this->config->get('config_language_id') . "') WHERE " . $where . " ORDER BY (p.quantity > 0) DESC, " . $sort_sql . " " . $order . ", LCASE(pd.name) ASC LIMIT " . (($page - 1) * $limit) . "," . $limit)->rows as $r) {
			$ids[] = (int)$r['product_id'];
		}

		$data['products'] = $this->cards($ids);

		$data['breadcrumbs'] = array(array('text' => $this->language->get('text_home'), 'href' => $this->url->link('common/home')));
		$acc = array();

		foreach (explode('_', $path) as $pid) {
			$acc[] = $pid;
			$c = $this->model_catalog_category->getCategory((int)$pid);

			if ($c) {
				$data['breadcrumbs'][] = array('text' => $c['name'], 'href' => $this->url->link('product/category', 'path=' . implode('_', $acc)));
			}
		}

		$this->document->setTitle($category['name'] . ' — ' . $this->config->get('config_name'));
		$this->document->addLink($this->url->link('product/category', 'path=' . $path), 'canonical');

		$data['heading_title'] = $category['name'];
		$data['thumb'] = '';
		$data['description'] = '';
		$data['categories'] = array();
		$data['text_compare'] = sprintf($this->language->get('text_compare'), isset($this->session->data['compare']) ? count($this->session->data['compare']) : 0);
		$data['compare'] = $this->url->link('product/compare');

		$base = $this->filterUrl($path, $sel);
		$base_q = html_entity_decode(parse_url($base, PHP_URL_QUERY), ENT_QUOTES, 'UTF-8');
		$base_q = preg_replace('/(^|&)route=[^&]*/', '', $base_q);
		$link = function ($extra) use ($base_q) {
			return $this->url->link('extension/module/vm_theme/catalog', ltrim($base_q, '&') . $extra);
		};

		$data['sorts'] = array();

		foreach (array(array('p.sort_order', 'ASC', 'text_default'), array('pd.name', 'ASC', 'text_name_asc'), array('pd.name', 'DESC', 'text_name_desc'), array('p.price', 'ASC', 'text_price_asc'), array('p.price', 'DESC', 'text_price_desc')) as $s) {
			$data['sorts'][] = array('text' => $this->language->get($s[2]), 'value' => $s[0] . '-' . $s[1], 'href' => $link('&sort=' . $s[0] . '&order=' . $s[1]));
		}

		$data['limits'] = array();

		foreach (array_unique(array($limit, 25, 50, 75, 100)) as $v) {
			$data['limits'][] = array('text' => $v, 'value' => $v, 'href' => $link('&sort=' . $sort . '&order=' . $order . '&limit=' . $v));
		}

		$pagination = new Pagination();
		$pagination->total = $total;
		$pagination->page = $page;
		$pagination->limit = $limit;
		$pagination->url = $link('&sort=' . $sort . '&order=' . $order . '&limit=' . $limit . '&page={page}');

		$data['pagination'] = $pagination->render();
		$data['results'] = sprintf($this->language->get('text_pagination'), $total ? (($page - 1) * $limit) + 1 : 0, ((($page - 1) * $limit) > ($total - $limit)) ? $total : ((($page - 1) * $limit) + $limit), $total, ceil($total / $limit));
		$data['sort'] = $sort;
		$data['order'] = $order;
		$data['limit'] = $limit;
		$data['text_empty'] = $t['text_f_empty'];
		$data['continue'] = $this->url->link('product/category', 'path=' . $path);
		$data['vm_filters'] = $this->filterPanel($cat_id, $path, $sel);
		$data['vm_filter_total'] = $total;

		$data['column_left'] = '';
		$data['column_right'] = '';
		$data['content_top'] = '';
		$data['content_bottom'] = '';
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		$this->response->setOutput($this->load->view('product/category', $data));
	}

	// =============================================================== account dashboard (1.4.1)
	private function accountPage(&$data) {
		if (!$this->customer->isLogged()) {
			return;
		}

		$this->load->model('account/order');
		$this->load->model('account/wishlist');

		$data['vm_acc_name'] = trim($this->customer->getFirstName());
		$data['vm_acc_email'] = $this->customer->getEmail();
		$data['vm_acc_logout'] = $this->url->link('account/logout', '', true);
		$data['vm_acc_orders_total'] = (int)$this->model_account_order->getTotalOrders();
		$data['vm_acc_wish_total'] = count((array)$this->model_account_wishlist->getWishlist());
		$data['vm_acc_cart_total'] = $this->cartCount();
		$data['vm_acc_cart'] = $this->url->link('checkout/cart');
		$menu = $this->menu();
		$data['vm_home'] = $menu ? $menu[0]['href'] : $this->url->link('common/home');
		$data['vm_acc_orders'] = array();

		foreach ((array)$this->model_account_order->getOrders(0, 3) as $o) {
			$data['vm_acc_orders'][] = array(
				'id'     => $o['order_id'],
				'date'   => date('d.m.Y', strtotime($o['date_added'])),
				'status' => $o['status'],
				'total'  => $this->currency->format($o['total'], $o['currency_code'], $o['currency_value']),
				'items'  => isset($o['products']) ? (int)$o['products'] : (int)$this->model_account_order->getTotalOrderProductsByOrderId($o['order_id']),
				'href'   => $this->url->link('account/order/info', 'order_id=' . $o['order_id'], true)
			);
		}
	}

	// =============================================================== home page sections (1.4.0)

	public static function catIcon($name) {
		$map = array(
			'підвіск|рульов|амортиз|подвес' => 'fa-life-ring', 'гальм|тормоз' => 'fa-circle-o-notch', 'фільтр|фильтр' => 'fa-filter',
			'охолодж|охлажд' => 'fa-snowflake-o', 'грм|ремен|ремн' => 'fa-cogs', 'двигун|двигат' => 'fa-cog', 'палив|топлив' => 'fa-tint',
			'вихлоп|выхлоп' => 'fa-cloud', 'датчик' => 'fa-tachometer', 'трансміс|трансмис|зчепл|сцепл' => 'fa-sliders', 'електр|электр|освітл|освещ|ламп' => 'fa-bolt',
			'кузов|склоочис|стеклоочис|дзеркал' => 'fa-car', 'олив|масл|хімі|хими|рідин|жидк' => 'fa-flask', 'аксесуар|аксессуар|інструмент|инструмент' => 'fa-wrench',
			'акці|акци|знижк|скидк' => 'fa-percent', 'шин|диск' => 'fa-dot-circle-o'
		);
		$n = mb_strtolower((string)$name, 'UTF-8');

		foreach ($map as $re => $icon) {
			if (preg_match('/' . $re . '/u', $n)) {
				return $icon;
			}
		}

		return 'fa-cubes';
	}

	public static function blockDefaults() {
		return array(
			'top' => array('hero' => 1, 'modules' => 2, 'carbar' => 3, 'benefits' => 4),
			'low' => array('hits' => 1, 'modules' => 2, 'promos' => 3, 'wall' => 4, 'makes' => 5, 'seo' => 6),
			'limit' => array('hits' => 10, 'wall' => 12, 'makes' => 18)
		);
	}

	// order, on/off and sizes of the home blocks (theme settings, tab "Home blocks")
	private function homeBlocks() {
		$d = self::blockDefaults();
		$cfg = $this->config->get('module_vm_theme_blocks');
		$cfg = is_array($cfg) ? $cfg : array();
		$out = array('top' => array(), 'low' => array(), 'limit' => $d['limit']);

		foreach (array('top', 'low') as $zone) {
			$list = array();

			foreach ($d[$zone] as $key => $sort) {
				$c = isset($cfg[$zone][$key]) && is_array($cfg[$zone][$key]) ? $cfg[$zone][$key] : null;
				$on = $c === null ? true : !empty($c['on']);

				if ($on) {
					$list[$key] = ($c !== null && isset($c['sort']) && $c['sort'] !== '') ? (int)$c['sort'] : $sort;
				}
			}

			asort($list);
			$out[$zone] = array_keys($list);
		}

		foreach ($d['limit'] as $k => $v) {
			if (isset($cfg['low'][$k]['limit']) && (int)$cfg['low'][$k]['limit'] > 0) {
				$out['limit'][$k] = min(60, (int)$cfg['low'][$k]['limit']);
			}
		}

		return $out;
	}

	private function manualPromos() {
		$rows = $this->config->get('module_vm_theme_promos');
		$out = array();

		if (!is_array($rows)) {
			return $out;
		}

		$t = $this->texts();
		$this->load->model('tool/image');

		foreach (array_values($rows) as $i => $r) {
			if (!is_array($r) || trim(isset($r['title']) ? $r['title'] : '') === '') {
				continue;
			}

			$out[] = array(
				'name'  => $r['title'],
				'text'  => isset($r['text']) ? $r['text'] : '',
				'href'  => !empty($r['link']) ? $r['link'] : '#',
				'tone'  => count($out) % 3,
				'icon'  => self::catIcon($r['title']),
				'image' => (!empty($r['image']) && is_file(DIR_IMAGE . $r['image'])) ? $this->model_tool_image->resize($r['image'], 160, 120) : ''
			);
		}

		return $out;
	}

	private function hero() {
		$t = $this->texts();
		$slides = $this->config->get('module_vm_theme_hero');
		$out = array();

		if (is_array($slides)) {
			$this->load->model('tool/image');

			foreach ($slides as $s) {
				if (!is_array($s) || trim(isset($s['title']) ? $s['title'] : '') === '') {
					continue;
				}

				$img = !empty($s['image']) && is_file(DIR_IMAGE . $s['image']) ? $this->model_tool_image->resize($s['image'], 640, 440) : '';
				$out[] = array(
					'badge'  => isset($s['badge']) ? $s['badge'] : '',
					'title'  => nl2br($s['title']),
					'text'   => isset($s['text']) ? $s['text'] : '',
					'button' => !empty($s['button']) ? $s['button'] : $t['text_hero_button'],
					'link'   => !empty($s['link']) ? $s['link'] : '',
					'price'  => isset($s['price']) ? $s['price'] : '',
					'image'  => $img
				);
			}
		}

		if (!$out && $this->config->get('module_vm_theme_hero_off') !== '1') {
			$out[] = array('badge' => $t['text_hero_badge'], 'title' => $t['text_hero_title'], 'text' => $t['text_hero_text'], 'button' => $t['text_hero_button'], 'link' => '', 'price' => '', 'image' => '');
		}

		$menu = $this->menu();

		foreach ($out as $k => $s) {
			if ($s['link'] === '') {
				$out[$k]['link'] = $menu ? $menu[0]['href'] : $this->url->link('product/search', 'search=');
			}
		}

		return $out;
	}

	// product count per category (whole subtree), active products only; cached for an hour
	private function categoryCounts() {
		$key = 'vm_home.catcounts.' . (int)$this->config->get('config_store_id') . '.' . (int)$this->config->get('config_language_id');
		$data = $this->vmCacheGet($key);

		if (is_array($data)) {
			return $data;
		}

		$p = DB_PREFIX;
		$rows = $this->db->query("SELECT cp.path_id AS category_id, MIN(cp.level) AS lvl, COUNT(DISTINCT p2c.product_id) AS total
			FROM `{$p}product_to_category` p2c
			INNER JOIN `{$p}product` pr ON (pr.product_id = p2c.product_id AND pr.status = '1')
			INNER JOIN `{$p}category_path` cp ON (cp.category_id = p2c.category_id)
			GROUP BY cp.path_id")->rows;

		$counts = array();

		foreach ($rows as $r) {
			$counts[(int)$r['category_id']] = (int)$r['total'];
		}

		$data = array();

		if ($counts) {
			$q = $this->db->query("SELECT c.category_id, c.parent_id, c.image, cd.name FROM `{$p}category` c
				INNER JOIN `{$p}category_to_store` c2s ON (c2s.category_id = c.category_id AND c2s.store_id = '" . (int)$this->config->get('config_store_id') . "')
				LEFT JOIN `{$p}category_description` cd ON (cd.category_id = c.category_id AND cd.language_id = '" . (int)$this->config->get('config_language_id') . "')
				WHERE c.status = '1' AND c.category_id IN (" . implode(',', array_keys($counts)) . ")");

			foreach ($q->rows as $r) {
				$data[] = array('id' => (int)$r['category_id'], 'parent' => (int)$r['parent_id'], 'name' => $r['name'], 'image' => $r['image'], 'count' => $counts[(int)$r['category_id']]);
			}
		}

		$this->vmCacheSet($key, $data);

		return $data;
	}

	private static function isOther($name) {
		return (bool)preg_match('/^(інші|прочие|другие|other)/iu', trim((string)$name));
	}

	private function catHref($id, $parent) {
		return $this->url->link('product/category', 'path=' . ($parent ? $parent . '_' : '') . $id);
	}

	private function homeSections(&$data) {
		$t = $this->texts();
		$p = DB_PREFIX;

		$bl = $this->homeBlocks();
		$data['vm_top_blocks'] = $bl['top'];
		$data['vm_blocks'] = $bl['low'];
		$lim = $bl['limit'];
		$data['vm_hero'] = in_array('hero', $bl['top'], true) ? $this->hero() : array();
		$seo = $this->config->get('module_vm_theme_seo_text');
		$code = basename((string)$this->config->get('config_language'));
		$data['vm_seo_text'] = (is_array($seo) && !empty($seo[$code])) ? html_entity_decode($seo[$code], ENT_QUOTES, 'UTF-8') : '';

		// hits: best sellers first, then fresh in-stock products with a photo
		$nh = in_array('hits', $bl['low'], true) ? $lim['hits'] : 0;
		$ids = $nh ? array_slice(array_keys($this->hitIds()), 0, $nh) : array();

		if ($nh && count($ids) < $nh) {
			$q = $this->db->query("SELECT p.product_id FROM `{$p}product` p INNER JOIN `{$p}product_to_store` p2s ON (p2s.product_id = p.product_id AND p2s.store_id = '" . (int)$this->config->get('config_store_id') . "')
				WHERE p.status = '1' AND p.quantity > 0 AND p.date_available <= NOW()" . ($ids ? " AND p.product_id NOT IN (" . implode(',', $ids) . ")" : '') . "
				ORDER BY (p.image <> '' AND p.image NOT LIKE '%placeholder%') DESC, p.date_added DESC LIMIT " . ($nh - count($ids)));

			foreach ($q->rows as $r) {
				$ids[] = (int)$r['product_id'];
			}
		}

		$products = $ids ? $this->enrichProducts($this->cards($ids)) : array();
		$tabs = array();

		if ($ids) {
			$q = $this->db->query("SELECT p2c.product_id, cp.path_id, cd.name FROM `{$p}product_to_category` p2c
				INNER JOIN `{$p}category_path` cp ON (cp.category_id = p2c.category_id AND cp.level = 0)
				LEFT JOIN `{$p}category_description` cd ON (cd.category_id = cp.path_id AND cd.language_id = '" . (int)$this->config->get('config_language_id') . "')
				WHERE p2c.product_id IN (" . implode(',', $ids) . ")");
			$by = array();

			foreach ($q->rows as $r) {
				if (self::isOther($r['name'])) {
					continue;
				}

				$by[(int)$r['product_id']][(int)$r['path_id']] = (int)$r['path_id'];
				$tabs[(int)$r['path_id']]['name'] = $r['name'];
				$tabs[(int)$r['path_id']]['n'] = (isset($tabs[(int)$r['path_id']]['n']) ? $tabs[(int)$r['path_id']]['n'] : 0) + 1;
			}

			foreach ($products as $k => $pr) {
				$products[$k]['vm_cats'] = isset($by[(int)$pr['product_id']]) ? ' c' . implode(' c', $by[(int)$pr['product_id']]) : '';
			}

			uasort($tabs, function ($a, $b) {
				return $b['n'] - $a['n'];
			});
			$tabs = array_slice($tabs, 0, 5, true);
		}

		$data['vm_hits'] = $products;
		$data['vm_hit_tabs'] = array();

		foreach ($tabs as $id => $tab) {
			if ($tab['n'] > 0 && count($tabs) > 1) {
				$data['vm_hit_tabs'][] = array('id' => $id, 'name' => $tab['name']);
			}
		}

		// promo tiles and category wall from the busiest categories
		$cats = $this->categoryCounts();
		$tops = array_values(array_filter($cats, function ($c) {
			return !$c['parent'] && !self::isOther($c['name']);
		}));
		$subs = array_values(array_filter($cats, function ($c) {
			return $c['parent'] && !self::isOther($c['name']);
		}));
		$by_count = function ($a, $b) {
			return $b['count'] - $a['count'];
		};
		usort($tops, $by_count);
		usort($subs, $by_count);

		$data['vm_promos'] = array();

		$manual = $this->manualPromos();

		foreach ($manual ? array() : array_slice($tops, 0, 3) as $i => $c) {
			$data['vm_promos'][] = array('name' => $c['name'], 'text' => sprintf($t['text_promo_count'], number_format($c['count'], 0, '', ' ')), 'href' => $this->catHref($c['id'], 0), 'tone' => $i, 'icon' => self::catIcon($c['name']));
		}

		$this->load->model('tool/image');
		$data['vm_wall'] = array();

		if ($manual) {
			$data['vm_promos'] = $manual;
		}

		foreach (array_slice($subs ? $subs : $tops, 0, in_array('wall', $bl['low'], true) ? $lim['wall'] : 0) as $c) {
			$data['vm_wall'][] = array(
				'name'  => $c['name'],
				'count' => $c['count'],
				'href'  => $this->catHref($c['id'], $c['parent']),
				'image' => ($c['image'] && is_file(DIR_IMAGE . $c['image'])) ? $this->model_tool_image->resize($c['image'], 200, 140) : '',
				'icon'  => self::catIcon($c['name'])
			);
		}

		// makes with parts
		$makes = $this->carMakesData();
		usort($makes, function ($a, $b) {
			return ($b['pop'] - $a['pop']) ? $b['pop'] - $a['pop'] : $b['count'] - $a['count'];
		});
		$data['vm_makes'] = array();

		foreach (array_slice($makes, 0, in_array('makes', $bl['low'], true) ? $lim['makes'] : 0) as $m) {
			$data['vm_makes'][] = array('name' => $m['name'], 'letter' => mb_substr($m['name'], 0, 1, 'UTF-8'), 'count' => $m['count'], 'href' => $this->url->link('extension/module/vm_theme/car', 'make_id=' . $m['id']));
		}

		usort($data['vm_makes'], function ($a, $b) {
			return strnatcasecmp($a['name'], $b['name']);
		});
	}

	// =============================================================== car picker (1.3.0)
	// Makes / models / years come from vm_make, vm_model, vm_product_vehicle (filled by V&M Catalog from BM Parts).

	private static $popular = array('volkswagen', 'vw', 'skoda', 'renault', 'toyota', 'ford', 'opel', 'hyundai', 'kia', 'bmw', 'mercedes-benz', 'audi', 'nissan', 'chevrolet', 'daewoo', 'mitsubishi', 'mazda', 'peugeot', 'citroen', 'honda', 'fiat', 'lexus', 'dacia', 'subaru');

	public static function decodeAll($a) {
		foreach ($a as $k => $v) {
			if (is_string($v)) {
				$a[$k] = html_entity_decode($v, ENT_QUOTES, 'UTF-8');
			}
		}

		return $a;
	}

	public static function prettyName($name) {
		$name = trim((string)$name);

		if ($name === '') {
			return $name;
		}

		return preg_replace_callback('/[A-ZА-ЯІЇЄ]{4,}/u', function ($m) {
			if (preg_match('/^(?=[MDCLXVI])M*(C[MD]|D?C{0,3})(X[CL]|L?X{0,3})(I[XV]|V?I{0,3})$/', $m[0])) {
				return $m[0];
			}

			return mb_convert_case($m[0], MB_CASE_TITLE, 'UTF-8');
		}, $name);
	}

	// "GOLF IV Variant (1J5)" -> "GOLF", "LAND CRUISER 200 (_J20_)" -> "LAND CRUISER", "A4 B8 (8K2)" -> "A4"
	public static function modelFamily($name) {
		$base = trim(preg_replace('/\(.*$/u', '', (string)$name));
		$tokens = preg_split('/\s+/u', $base);
		$out = array();
		$body = '/^(variant|avant|turnier|kombi|combi|estate|wagon|touring|sportback|sportwagen|sw|break|bus|van|kasten|box|platform|pickup|pick-up|hatchback|sedan|saloon|liftback|coupe|coupé|cabrio|cabriolet|convertible|roadster|limousine|tourer|grandtour|universal|shooting|allroad|cross|plus|classic|praktik|седан|универсал|універсал|пикап|пікап|купе|кабрио|кабріо|кабриолет|кабріолет|фургон|автобус|хэтчбек|хетчбек|хечбек|минивэн|мінівен|комби|комбі|лимузин|лімузин|наклонная|шасси|шасі|бортовой|бортовий)$/iu';

		foreach ($tokens as $i => $tk) {
			if ($tk === '') {
				continue;
			}

			if ($i > 0 && (preg_match('/^(?=[MDCLXVI])M*(C[MD]|D?C{0,3})(X[CL]|L?X{0,3})(I[XV]|V?I{0,3})$/i', $tk) || preg_match('/^[A-Z]{0,2}\d/u', $tk) || preg_match($body, $tk))) {
				break;
			}

			$out[] = $tk;

			if (count($out) >= 3) {
				break;
			}
		}

		return $out ? implode(' ', $out) : $base;
	}

	// ---------------- car reference (AUTO.RIA names + generations over the supplier fitment data), 1.8.0

	// same rules as VmCatalogRia::familyKey(): "C-KLASSE (W204)" -> "c", "3 Series" -> "3", "GOLF IV (1J1)" -> "golf"
	public static function familyKey($name) {
		$fam = preg_replace('/[\s\-]*(class|klasse|series|serie|серія|клас)\b/iu', '', self::modelFamily($name));
		$fam = mb_strtolower(trim($fam), 'UTF-8');
		$fam = strtr($fam, array('š' => 's', 'ë' => 'e', 'é' => 'e', 'è' => 'e', 'ö' => 'o', 'ü' => 'u', 'ä' => 'a', 'ç' => 'c', 'ã' => 'a', 'á' => 'a', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ø' => 'o', 'å' => 'a', 'ž' => 'z', 'č' => 'c', 'ř' => 'r'));

		return preg_replace('/[^a-z0-9а-яіїєґ]+/u', '', $fam);
	}

	private function riaReady() {
		static $ok = null;

		if ($ok === null) {
			$ok = $this->hasTable('vm_ria_gen') && $this->hasTable('vm_ria_model') && $this->hasTable('vm_ria_make')
				&& (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . DB_PREFIX . "vm_ria_gen`")->row['n'] > 0;
		}

		return $ok;
	}

	// all models of the same make and family that have fitment rows ("GOLF IV (1J1)", "GOLF V (1K1)", "Golf" ...)
	private function familyIds($model_id) {
		static $memo = array();
		$model_id = (int)$model_id;

		if (isset($memo[$model_id])) {
			return $memo[$model_id];
		}

		$row = $this->db->query("SELECT make_id, name FROM `" . DB_PREFIX . "vm_model` WHERE model_id = '" . $model_id . "'")->row;

		if (!$row) {
			return $memo[$model_id] = array();
		}

		$key = self::familyKey($row['name']);
		$ids = array();

		foreach ($this->db->query("SELECT model_id, name FROM `" . DB_PREFIX . "vm_model` WHERE make_id = '" . (int)$row['make_id'] . "'")->rows as $m) {
			if (self::familyKey($m['name']) === $key) {
				$ids[] = (int)$m['model_id'];
			}
		}

		return $memo[$model_id] = $ids ? $ids : array($model_id);
	}

	// generation number in a supplier model name: "OCTAVIA II (1Z3)" -> "II", "GOLF IV Variant (1J5)" -> "IV"; '' if none
	private static function modelRoman($name) {
		$base = trim(preg_replace('/\(.*$/u', '', (string)$name));

		foreach (array_slice(preg_split('/\s+/u', $base), 1) as $tk) {
			if (preg_match('/^(I|II|III|IV|V|VI|VII|VIII|IX|X|XI|XII)$/', $tk)) {
				return $tk;
			}
		}

		return '';
	}

	// "III покоління/A7" -> "III"
	private static function genRoman($name) {
		return preg_match('/^\s*(I|II|III|IV|V|VI|VII|VIII|IX|X|XI|XII)\b/u', (string)$name, $m) ? $m[1] : '';
	}

	private function riaModel($make_id, $fkey) {
		static $memo = array();
		$k = (int)$make_id . ':' . $fkey;

		if (!array_key_exists($k, $memo)) {
			$memo[$k] = $this->riaReady() ? $this->db->query("SELECT rm.ria_id, rm.name FROM `" . DB_PREFIX . "vm_ria_model` rm INNER JOIN `" . DB_PREFIX . "vm_ria_make` mk ON (mk.ria_id = rm.ria_make_id)
				WHERE mk.make_id = '" . (int)$make_id . "' AND rm.fkey = '" . $this->db->escape($fkey) . "' ORDER BY rm.gens_at DESC LIMIT 1")->row : array();
		}

		return $memo[$k];
	}

	private function riaMakeName($make_id) {
		static $memo = array();

		if (!array_key_exists($make_id, $memo)) {
			$memo[$make_id] = $this->riaReady() ? (string)($this->db->query("SELECT name FROM `" . DB_PREFIX . "vm_ria_make` WHERE make_id = '" . (int)$make_id . "' ORDER BY ria_id LIMIT 1")->row['name'] ?? '') : '';
		}

		return $memo[$make_id];
	}

	// "III покоління/A7" -> "III A7", "VII покоління (FL)/Typ 5G" -> "VII (FL) Typ 5G", "VIII покоління" -> "VIII"
	private static function genShort($name) {
		$name = trim((string)$name);

		if (preg_match('/^\s*([IVXLC]+)\s*поколін[а-яіїєґ]*\s*(\(FL\))?\s*\/*\s*(.*)$/iu', $name, $m)) {
			return trim($m[1] . ($m[2] !== '' ? ' ' . $m[2] : '') . ($m[3] !== '' ? ' ' . trim($m[3], ' /') : ''));
		}

		$pos = mb_strpos($name, '/');

		return $pos !== false ? trim(mb_substr($name, $pos + 1), ' /') : $name;
	}

	// SQL on vm_product_vehicle rows (alias pv) for a chosen car: family models + exact year, or a generation:
	// the part's years must overlap the generation by at least 3 years (or the whole generation if shorter),
	// so a part for the next generation that starts in the last year of this one is not shown.
	private function carCond($car) {
		$ids = !empty($car['model_ids']) ? $car['model_ids'] : array((int)$car['model_id']);
		$sql = "pv.model_id IN (" . implode(',', array_map('intval', $ids)) . ")";
		$now = (int)date('Y');

		if (!empty($car['year'])) {
			$y = (int)$car['year'];
			$sql .= " AND (pv.year_from = 0 OR pv.year_from <= '" . $y . "') AND (pv.year_to = 0 OR pv.year_to >= '" . $y . "')";
		} elseif (!empty($car['gen_yf'])) {
			$gf = (int)$car['gen_yf'];
			$gt = !empty($car['gen_yt']) ? (int)$car['gen_yt'] : $now;
			$need = max(1, min(3, $gt - $gf + 1));
			$overlap = "(LEAST(IF(pv.year_to = 0, " . $now . ", pv.year_to), " . $gt . ") - GREATEST(pv.year_from, " . $gf . ") + 1)";
			$roman = !empty($car['gen_roman']) ? $car['gen_roman'] : '';
			$same = $plain = array();

			// supplier models that carry a generation number are matched by that number (OCTAVIA II <-> II покоління),
			// the rest by years
			foreach ($ids as $id) {
				$r = $roman !== '' && isset($car['model_names'][$id]) ? self::modelRoman($car['model_names'][$id]) : '';

				if ($r === '') {
					$plain[] = (int)$id;
				} elseif ($r === $roman) {
					$same[] = (int)$id;
				}
			}

			$or = array();

			if ($same) {
				$or[] = "(pv.model_id IN (" . implode(',', $same) . ") AND (pv.year_from = 0 OR " . $overlap . " >= 1))";
			}

			if ($plain) {
				$or[] = "(pv.model_id IN (" . implode(',', $plain) . ") AND (pv.year_from = 0 OR " . $overlap . " >= " . $need . "))";
			}

			$sql = $or ? '(' . implode(' OR ', $or) . ')' : '0';
		}

		// engine chosen: parts linked to that engine, plus parts of this model that have no engine list at all
		if (!empty($car['eng_ids'])) {
			$eng = implode(',', array_map('intval', $car['eng_ids']));
			$sql .= " AND (pv.product_id IN (SELECT pe.product_id FROM `" . DB_PREFIX . "vm_product_engine` pe WHERE pe.engine_id IN (" . $eng . "))
				OR NOT EXISTS (SELECT 1 FROM `" . DB_PREFIX . "vm_product_engine` pe2 INNER JOIN `" . DB_PREFIX . "vm_engine` e2 ON (e2.engine_id = pe2.engine_id) WHERE pe2.product_id = pv.product_id AND e2.model_id = pv.model_id))";
		}

		return $sql;
	}

	// ---------------- engines (1.8.1): from the supplier fitment ("1.4 TSI 140 к.с.", 2012-now)

	private function enginesReady() {
		static $ok = null;

		if ($ok === null) {
			$ok = $this->hasTable('vm_engine') && $this->hasTable('vm_product_engine');
		}

		return $ok;
	}

	// family models allowed for a generation choice (same generation number, or no number)
	private function genModelIds($car) {
		$ids = !empty($car['model_ids']) ? $car['model_ids'] : array((int)$car['model_id']);
		$roman = !empty($car['gen_roman']) ? $car['gen_roman'] : '';

		if ($roman === '' || empty($car['model_names'])) {
			return $ids;
		}

		$out = array();

		foreach ($ids as $id) {
			$r = isset($car['model_names'][$id]) ? self::modelRoman($car['model_names'][$id]) : '';

			if ($r === '' || $r === $roman) {
				$out[] = (int)$id;
			}
		}

		return $out ? $out : $ids;
	}

	// engines of the chosen model (+ generation / year), one row per engine name
	private function carEnginesData($car) {
		if (!$car || !$car['model_id'] || !$this->enginesReady()) {
			return array();
		}

		$ck = $this->carCacheKey('eng.' . (int)$car['model_id'] . '.' . (int)$car['gen'] . '.' . (int)$car['year']);
		$hit = $this->vmCacheGet($ck, 21600);

		if (is_array($hit)) {
			return $hit;
		}

		$res = $this->carEnginesBuild($car);
		$this->vmCacheSet($ck, $res);

		return $res;
	}

	private function carEnginesBuild($car) {
		$ids = $this->genModelIds($car);
		$now = (int)date('Y');
		$cond = "e.model_id IN (" . implode(',', $ids) . ")";

		if (!empty($car['year'])) {
			$y = (int)$car['year'];
			$cond .= " AND (e.year_from = 0 OR e.year_from <= '" . $y . "') AND (e.year_to = 0 OR e.year_to >= '" . $y . "')";
		} elseif (!empty($car['gen_yf'])) {
			$gf = (int)$car['gen_yf'];
			$gt = !empty($car['gen_yt']) ? (int)$car['gen_yt'] : $now;
			$cond .= " AND (e.year_from = 0 OR (LEAST(IF(e.year_to = 0, " . $now . ", e.year_to), " . $gt . ") - GREATEST(e.year_from, " . $gf . ") + 1) >= 1)";
		}

		$rows = $this->db->query("SELECT MIN(e.engine_id) AS id, MIN(e.name) AS name, MIN(NULLIF(e.year_from, 0)) AS yf, MAX(e.year_to) AS yt, SUM(e.year_from > 0 AND e.year_to = 0) AS open_end, COUNT(DISTINCT pe.product_id) AS n
			FROM `" . DB_PREFIX . "vm_engine` e
			INNER JOIN `" . DB_PREFIX . "vm_product_engine` pe ON (pe.engine_id = e.engine_id)
			INNER JOIN `" . DB_PREFIX . "product` p ON (p.product_id = pe.product_id AND p.status = '1')
			WHERE " . $cond . " GROUP BY LOWER(e.name)")->rows;

		$t = $this->texts();
		$out = array();

		foreach ($rows as $r) {
			$out[] = array('id' => (int)$r['id'], 'name' => $r['name'], 'years' => $r['yf'] ? $r['yf'] . '–' . (($r['open_end'] || !$r['yt']) ? $t['text_now'] : $r['yt']) : '', 'count' => (int)$r['n']);
		}

		usort($out, function ($a, $b) {
			return strnatcasecmp($a['name'], $b['name']);
		});

		return $out;
	}

	public function carEngines() {
		$g = $this->request->get;
		$car = $this->carInfo(isset($g['make_id']) ? (int)$g['make_id'] : 0, isset($g['model_id']) ? (int)$g['model_id'] : 0, isset($g['year']) ? (int)$g['year'] : 0, isset($g['gen']) ? (int)$g['gen'] : 0);
		$this->jsonOut($this->carEnginesData($car));
	}

	// changes when the supplier fitment is rebuilt, so cached car lists never outlive the data
	private function fitStamp() {
		static $st = null;

		if ($st === null) {
			$j = is_file(DIR_STORAGE . 'upload/vm_catalog/cars_rebuild.json') ? json_decode((string)@file_get_contents(DIR_STORAGE . 'upload/vm_catalog/cars_rebuild.json'), true) : null;
			$st = is_array($j) && !empty($j['finished']) ? (string)(int)$j['finished'] : (is_array($j) ? 'run' . (int)floor(time() / 600) : '0');

			// and when the AUTO.RIA reference grows (new generations), so year lists pick them up
			if ($this->hasTable('vm_ria_gen')) {
				$st .= '.g' . (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . DB_PREFIX . "vm_ria_gen`")->row['n'];
			}
		}

		return $st;
	}

	private function carCacheKey($what) {
		return 'vm_car.' . $what . '.' . (int)$this->config->get('config_store_id') . '.' . $this->fitStamp();
	}

	private function carActiveJoin() {
		return " INNER JOIN `" . DB_PREFIX . "product` p ON (p.product_id = pv.product_id AND p.status = '1')
			INNER JOIN `" . DB_PREFIX . "product_to_store` p2s ON (p2s.product_id = p.product_id AND p2s.store_id = '" . (int)$this->config->get('config_store_id') . "')";
	}

	private function carMakesData() {
		if (!$this->vmTablesExist()) {
			return array();
		}

		$data = $this->vmCacheGet($this->carCacheKey('makes2.' . ($this->riaReady() ? 'r' : 'b')));

		if (is_array($data)) {
			return $data;
		}

		$rows = $this->db->query("SELECT mk.make_id, mk.name, COUNT(DISTINCT pv.product_id) AS total FROM `" . DB_PREFIX . "vm_product_vehicle` pv
			" . $this->carActiveJoin() . "
			INNER JOIN `" . DB_PREFIX . "vm_model` md ON (md.model_id = pv.model_id)
			INNER JOIN `" . DB_PREFIX . "vm_make` mk ON (mk.make_id = md.make_id AND mk.status = '1')
			GROUP BY mk.make_id")->rows;

		$data = array();

		foreach ($rows as $r) {
			$key = mb_strtolower($r['name'], 'UTF-8');
			$pop = array_search($key, self::$popular);
			$ria = $this->riaMakeName((int)$r['make_id']);
			$data[] = array('id' => (int)$r['make_id'], 'name' => $ria !== '' ? $ria : self::prettyName($r['name']), 'count' => (int)$r['total'], 'pop' => $pop === false ? 0 : 100 - $pop);
		}

		usort($data, function ($a, $b) {
			return strnatcasecmp($a['name'], $b['name']);
		});

		$this->vmCacheSet($this->carCacheKey('makes2.' . ($this->riaReady() ? 'r' : 'b')), $data);

		return $data;
	}

	private function carModelsData($make_id) {
		$make_id = (int)$make_id;

		if (!$make_id || !$this->vmTablesExist()) {
			return array();
		}

		$ckey = $this->carCacheKey('models2.' . $make_id . '.' . ($this->riaReady() ? 'r' : 'b'));
		$data = $this->vmCacheGet($ckey);

		if (is_array($data)) {
			return $data;
		}

		$rows = $this->db->query("SELECT md.model_id, md.name, pv.product_id, pv.year_from, pv.year_to
			FROM `" . DB_PREFIX . "vm_product_vehicle` pv " . $this->carActiveJoin() . "
			INNER JOIN `" . DB_PREFIX . "vm_model` md ON (md.model_id = pv.model_id)
			WHERE md.make_id = '" . $make_id . "'")->rows;

		$fam = array();

		foreach ($rows as $r) {
			$k = self::familyKey($r['name']);

			if (!isset($fam[$k])) {
				$fam[$k] = array('id' => (int)$r['model_id'], 'names' => array(), 'products' => array(), 'yf' => 0, 'yt' => 0, 'open' => false);
			}

			$f = &$fam[$k];
			$f['id'] = min($f['id'], (int)$r['model_id']);
			$f['names'][$r['name']] = true;
			$f['products'][(int)$r['product_id']] = true;

			if ((int)$r['year_from']) {
				$f['yf'] = $f['yf'] ? min($f['yf'], (int)$r['year_from']) : (int)$r['year_from'];
				$f['open'] = $f['open'] || !(int)$r['year_to'];
				$f['yt'] = max($f['yt'], (int)$r['year_to']);
			}

			unset($f);
		}

		$now = $this->texts()['text_now'];
		$data = array();

		foreach ($fam as $k => $f) {
			$ria = $this->riaModel($make_id, $k);

			if ($ria) {
				$name = $ria['name'];
			} else {
				// no reference name: the shortest supplier name of the family, without the body code
				$names = array_keys($f['names']);
				usort($names, function ($a, $b) {
					return mb_strlen($a) - mb_strlen($b);
				});
				$name = self::prettyName(self::modelFamily($names[0]));
			}

			$years = $f['yf'] ? $f['yf'] . '–' . (($f['open'] || !$f['yt']) ? $now : $f['yt']) : '';
			$data[] = array('id' => $f['id'], 'name' => $name, 'family' => $name, 'years' => $years, 'yf' => $f['yf'], 'count' => count($f['products']));
		}

		usort($data, function ($a, $b) {
			return strnatcasecmp($a['name'], $b['name']);
		});

		$this->vmCacheSet($ckey, $data);

		return $data;
	}

	private function carYearsData($model_id) {
		$model_id = (int)$model_id;

		if (!$model_id || !$this->vmTablesExist()) {
			return array();
		}

		$ck = $this->carCacheKey('years2.' . $model_id . '.' . ($this->riaReady() ? 'r' : 'b'));
		$hit = $this->vmCacheGet($ck, 21600);

		if (is_array($hit)) {
			return $hit;
		}

		$res = $this->carYearsBuild($model_id);
		$this->vmCacheSet($ck, $res);

		return $res;
	}

	private function carYearsBuild($model_id) {
		$ids = $this->familyIds($model_id);
		$query = $this->db->query("SELECT DISTINCT pv.year_from, pv.year_to FROM `" . DB_PREFIX . "vm_product_vehicle` pv " . $this->carActiveJoin() . " WHERE pv.model_id IN (" . implode(',', $ids) . ") AND pv.year_from > 0");

		$current = (int)date('Y');
		$years = array();

		foreach ($query->rows as $row) {
			$from = max(1950, (int)$row['year_from']);
			$to = (int)$row['year_to'] ? min((int)$row['year_to'], $current + 1) : $current;

			for ($y = $from; $y <= $to && $y - $from < 80; $y++) {
				$years[$y] = $y;
			}
		}

		krsort($years);
		$years = array_values($years);

		// with the AUTO.RIA reference: the years grouped by generation
		$row = $this->db->query("SELECT make_id, name FROM `" . DB_PREFIX . "vm_model` WHERE model_id = '" . $model_id . "'")->row;
		$ria = $row ? $this->riaModel($row['make_id'], self::familyKey($row['name'])) : array();

		if (!$ria) {
			return $years;
		}

		$gens = array();
		$used = array();
		$names = array();

		foreach ($this->db->query("SELECT model_id, name FROM `" . DB_PREFIX . "vm_model` WHERE model_id IN (" . implode(',', $ids) . ")")->rows as $mn) {
			$names[(int)$mn['model_id']] = $mn['name'];
		}

		foreach ($this->db->query("SELECT gen_id, name, year_from, year_to FROM `" . DB_PREFIX . "vm_ria_gen` WHERE ria_model_id = '" . (int)$ria['ria_id'] . "' AND year_from > 0 ORDER BY year_from DESC, gen_id")->rows as $g) {
			$gf = (int)$g['year_from'];
			$gt = (int)$g['year_to'] ? (int)$g['year_to'] : $current;
			$list = array();

			foreach ($years as $y) {
				if ($y >= $gf && $y <= $gt) {
					$list[] = $y;
					$used[$y] = true;
				}
			}

			if ($list) {
				$car = array('model_ids' => $ids, 'model_names' => $names, 'gen_yf' => $gf, 'gen_yt' => (int)$g['year_to'], 'gen_roman' => self::genRoman($g['name']));
				$n = (int)$this->db->query("SELECT COUNT(DISTINCT pv.product_id) AS n FROM `" . DB_PREFIX . "vm_product_vehicle` pv " . $this->carActiveJoin() . " WHERE " . $this->carCond($car))->row['n'];

				if ($n) {
					$gens[] = array('id' => (int)$g['gen_id'], 'name' => self::genShort($g['name']), 'full' => $g['name'], 'yf' => $gf, 'yt' => (int)$g['year_to'], 'years' => $list, 'n' => $n);
				}
			}
		}

		if (!$gens) {
			return $years;
		}

		$rest = array_values(array_filter($years, function ($y) use ($used) {
			return !isset($used[$y]);
		}));

		return array('gens' => $gens, 'rest' => $rest);
	}

	private function jsonOut($data) {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: public, max-age=600');
		$this->response->setOutput(json_encode($data, JSON_UNESCAPED_UNICODE));
	}

	public function carMakes() {
		$this->jsonOut($this->carMakesData());
	}

	public function carModels() {
		$this->jsonOut($this->carModelsData(isset($this->request->get['make_id']) ? $this->request->get['make_id'] : 0));
	}

	public function carYears() {
		$this->jsonOut($this->carYearsData(isset($this->request->get['model_id']) ? $this->request->get['model_id'] : 0));
	}

	// cookie "make-model-year"; make only is allowed for the results page, the garage needs a model
	private function carCookie() {
		$c = array('make_id' => 0, 'model_id' => 0, 'year' => 0, 'gen' => 0, 'eng' => 0);

		if (!empty($this->request->cookie['vm_car'])) {
			$parts = array_map('intval', explode('-', (string)$this->request->cookie['vm_car']));
			$c['make_id'] = isset($parts[0]) ? $parts[0] : 0;
			$c['model_id'] = isset($parts[1]) ? $parts[1] : 0;
			$c['year'] = isset($parts[2]) ? $parts[2] : 0;
			$c['gen'] = isset($parts[3]) ? $parts[3] : 0;
			$c['eng'] = isset($parts[4]) ? $parts[4] : 0;
		}

		return $c;
	}

	// selection + human names, or false
	private function carInfo($make_id, $model_id = 0, $year = 0, $gen = 0, $eng = 0) {
		if (!$make_id || !$this->vmTablesExist()) {
			return false;
		}

		$make = $this->db->query("SELECT make_id, name FROM `" . DB_PREFIX . "vm_make` WHERE make_id = '" . (int)$make_id . "'")->row;

		if (!$make) {
			return false;
		}

		$make_name = $this->riaMakeName((int)$make_id);
		$make_name = $make_name !== '' ? $make_name : self::prettyName($make['name']);
		$info = array('make_id' => (int)$make_id, 'model_id' => 0, 'model_ids' => array(), 'year' => 0, 'gen' => 0, 'gen_yf' => 0, 'gen_yt' => 0, 'gen_name' => '', 'eng' => 0, 'eng_ids' => array(), 'eng_name' => '', 'make' => $make_name, 'model' => '', 'label' => $make_name);

		if ($model_id) {
			$model = $this->db->query("SELECT model_id, name FROM `" . DB_PREFIX . "vm_model` WHERE model_id = '" . (int)$model_id . "' AND make_id = '" . (int)$make_id . "'")->row;

			if ($model) {
				$fkey = self::familyKey($model['name']);
				$ria = $this->riaModel($make_id, $fkey);
				$info['model_id'] = (int)$model_id;
				$info['model_ids'] = $this->familyIds($model_id);
				$info['model_names'] = array();

				foreach ($this->db->query("SELECT model_id, name FROM `" . DB_PREFIX . "vm_model` WHERE model_id IN (" . implode(',', $info['model_ids']) . ")")->rows as $mn) {
					$info['model_names'][(int)$mn['model_id']] = $mn['name'];
				}
				$info['model'] = $ria ? $ria['name'] : self::prettyName(self::modelFamily($model['name']));
				$info['label'] .= ' ' . $info['model'];

				if ($gen && $ria) {
					$g = $this->db->query("SELECT gen_id, name, year_from, year_to FROM `" . DB_PREFIX . "vm_ria_gen` WHERE gen_id = '" . (int)$gen . "' AND ria_model_id = '" . (int)$ria['ria_id'] . "'")->row;

					if ($g) {
						$info['gen'] = (int)$g['gen_id'];
						$info['gen_yf'] = (int)$g['year_from'];
						$info['gen_yt'] = (int)$g['year_to'];
						$info['gen_name'] = self::genShort($g['name']);
						$info['gen_roman'] = self::genRoman($g['name']);
						$info['label'] .= ' ' . $info['gen_name'];
					}
				}

				if ($year >= 1950 && $year <= (int)date('Y') + 1) {
					$info['year'] = (int)$year;
					$info['label'] .= ', ' . (int)$year;
				} elseif ($info['gen']) {
					$info['label'] .= ' (' . $info['gen_yf'] . '–' . ($info['gen_yt'] ? $info['gen_yt'] : $this->texts()['text_now']) . ')';
				}

				if ($eng && $this->enginesReady()) {
					$e = $this->db->query("SELECT name FROM `" . DB_PREFIX . "vm_engine` WHERE engine_id = '" . (int)$eng . "' AND model_id IN (" . implode(',', $info['model_ids']) . ")")->row;

					if ($e) {
						$info['eng'] = (int)$eng;
						$info['eng_name'] = $e['name'];
						$info['eng_ids'] = array_map('intval', array_column($this->db->query("SELECT engine_id FROM `" . DB_PREFIX . "vm_engine` WHERE model_id IN (" . implode(',', $info['model_ids']) . ") AND name = '" . $this->db->escape($e['name']) . "'")->rows, 'engine_id'));
						$info['label'] .= ', ' . $e['name'];
					}
				}
			}
		}

		$info['href'] = $this->url->link('extension/module/vm_theme/car', 'make_id=' . $info['make_id'] . ($info['model_id'] ? '&model_id=' . $info['model_id'] : '') . ($info['gen'] ? '&gen=' . $info['gen'] : '') . ($info['year'] ? '&year=' . $info['year'] : '') . ($info['eng'] ? '&eng=' . $info['eng'] : ''));

		return $info;
	}

	private function garage() {
		static $g = null;

		if ($g === null) {
			$c = $this->carCookie();
			$g = ($c['make_id'] && $c['model_id']) ? $this->carInfo($c['make_id'], $c['model_id'], $c['year'], $c['gen'], $c['eng']) : false;

			if ($g && !$g['model_id']) {
				$g = false;
			}
		}

		return $g;
	}

	// data for the picker bar + the JS config
	private function carBar(&$data, $sel = null) {
		if (!$this->vmTablesExist()) {
			return;
		}

		$t = $this->texts();
		$garage = $this->garage();

		if ($sel === null) {
			$sel = $garage ? $garage : array('make_id' => 0, 'model_id' => 0, 'year' => 0, 'make' => '', 'model' => '');
		}

		$data['vm_garage'] = $garage;
		$data['vm_carbar'] = array(
			'cfg' => json_encode(array(
				'sel'      => array('make_id' => (int)$sel['make_id'], 'model_id' => (int)$sel['model_id'], 'year' => (int)$sel['year'], 'gen' => isset($sel['gen']) ? (int)$sel['gen'] : 0, 'gen_name' => isset($sel['gen_name']) ? $sel['gen_name'] : '', 'eng' => isset($sel['eng']) ? (int)$sel['eng'] : 0, 'eng_name' => isset($sel['eng_name']) ? $sel['eng_name'] : '', 'make' => isset($sel['make']) ? $sel['make'] : '', 'model' => isset($sel['model']) ? $sel['model'] : ''),
				'garage'   => $garage ? $garage['label'] : '',
				'urls'     => array(
					'makes'   => html_entity_decode($this->url->link('extension/module/vm_theme/carMakes'), ENT_QUOTES, 'UTF-8'),
					'models'  => html_entity_decode($this->url->link('extension/module/vm_theme/carModels'), ENT_QUOTES, 'UTF-8'),
					'years'   => html_entity_decode($this->url->link('extension/module/vm_theme/carYears'), ENT_QUOTES, 'UTF-8'),
					'engines' => $this->enginesReady() ? html_entity_decode($this->url->link('extension/module/vm_theme/carEngines'), ENT_QUOTES, 'UTF-8') : '',
					'results' => html_entity_decode($this->url->link('extension/module/vm_theme/car'), ENT_QUOTES, 'UTF-8'),
					'clear'   => html_entity_decode($this->url->link('extension/module/vm_theme/carClear'), ENT_QUOTES, 'UTF-8')
				),
				't' => self::decodeAll(array(
					'make' => $t['text_car_make'], 'model' => $t['text_car_model'], 'year' => $t['text_car_year'],
					'now' => $t['text_now'], 'engine' => $t['text_car_engine'], 'all_engines' => $t['text_car_all_engines'], 'all_years' => $t['text_car_all_years'], 'all_gen' => $t['text_car_all_gen'], 'other_years' => $t['text_car_other_years'], 'all_models' => $t['text_car_all_models'], 'popular' => $t['text_car_popular'], 'all_makes' => $t['text_car_all_makes'],
					'search_make' => $t['text_car_search_make'], 'search_model' => $t['text_car_search_model'], 'nothing' => $t['text_car_nothing'],
					'loading' => $t['text_car_loading'], 'show' => $t['text_car_show'], 'show_n' => $t['text_car_show_n'], 'parts' => $t['text_car_parts'], 'pick_make' => $t['text_car_pick_make'], 'back' => $t['text_car_back'], 'title' => $t['text_car_title'], 'forget' => $t['text_car_forget']
				))
			), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
		);
	}

	private function carBarHtml($compact, $label = '') {
		return $this->load->view('extension/module/vm_carbar', array(
			'carbar_label'   => $label,
			'vm_t'           => $this->texts(),
			'vm_garage'      => $this->garage(),
			'carbar_garage'  => !$compact,
			'carbar_compact' => $compact
		));
	}

	public function carClear() {
		setcookie('vm_car', '', time() - 3600, '/');

		$back = isset($this->request->server['HTTP_REFERER']) ? html_entity_decode($this->request->server['HTTP_REFERER'], ENT_QUOTES, 'UTF-8') : '';
		$host = parse_url((string)$this->config->get('config_url'), PHP_URL_HOST);

		if (!$back || parse_url($back, PHP_URL_HOST) !== $host || strpos($back, 'vm_theme/car') !== false) {
			$back = $this->url->link('common/home');
		}

		$this->response->redirect($back);
	}

	// results page: all parts for the chosen car, with category chips
	public function car() {
		$make_id = isset($this->request->get['make_id']) ? (int)$this->request->get['make_id'] : 0;
		$model_id = isset($this->request->get['model_id']) ? (int)$this->request->get['model_id'] : 0;
		$year = isset($this->request->get['year']) ? (int)$this->request->get['year'] : 0;
		$cat = isset($this->request->get['cat']) ? (int)$this->request->get['cat'] : 0;
		$gen = isset($this->request->get['gen']) ? (int)$this->request->get['gen'] : 0;
		$eng = isset($this->request->get['eng']) ? (int)$this->request->get['eng'] : 0;

		$info = $this->carInfo($make_id, $model_id, $year, $gen, $eng);

		if (!$info) {
			$this->response->redirect($this->url->link('common/home'));

			return;
		}

		$make_id = $info['make_id'];
		$model_id = $info['model_id'];
		$year = $info['year'];

		$gen = $info['gen'];
		$eng = $info['eng'];
		$cookie = $make_id . '-' . $model_id . '-' . $year . '-' . $gen . '-' . $eng;
		setcookie('vm_car', $cookie, time() + 86400 * 180, '/');
		$this->request->cookie['vm_car'] = $cookie;

		$this->load->language('product/category');
		$this->load->model('catalog/product');
		$this->load->model('tool/image');

		$t = $this->texts();
		$lang = (int)$this->config->get('config_language_id');
		$theme = $this->config->get('config_theme');
		$p = DB_PREFIX;

		$where = $model_id ? $this->carCond($info) : "pv.model_id IN (SELECT model_id FROM `{$p}vm_model` WHERE make_id = '" . $make_id . "')";

		$from = " FROM `{$p}vm_product_vehicle` pv " . $this->carActiveJoin() . " LEFT JOIN `{$p}product_description` pd ON (pd.product_id = p.product_id AND pd.language_id = '" . $lang . "')";

		// category chips: top-level sections first, then subcategories of the chosen section
		$chips = array();
		$base = 'make_id=' . $make_id . ($model_id ? '&model_id=' . $model_id : '') . ($gen ? '&gen=' . $gen : '') . ($year ? '&year=' . $year : '') . ($eng ? '&eng=' . $eng : '');
		// the heaviest query of the page: counts per category for this car; cached for 30 minutes
		$ck = 'vm_carcats.' . md5($where . '|' . (int)$this->config->get('config_store_id'));
		$cat_rows = $this->vmCacheGet($ck, 1800);

		if (!is_array($cat_rows)) {
			$cat_rows = $this->db->query("SELECT cp.path_id AS category_id, cp.level, COUNT(DISTINCT p.product_id) AS total" . $from . "
				INNER JOIN `{$p}product_to_category` p2c ON (p2c.product_id = p.product_id)
				INNER JOIN `{$p}category_path` cp ON (cp.category_id = p2c.category_id)
				WHERE " . $where . " GROUP BY cp.path_id, cp.level")->rows;
			$this->vmCacheSet($ck, $cat_rows);
		}

		$parent_of = array();
		$counts = array();

		foreach ($cat_rows as $r) {
			$counts[(int)$r['category_id']] = (int)$r['total'];
		}

		if ($counts) {
			$names = array();
			$q = $this->db->query("SELECT c.category_id, c.parent_id, cd.name FROM `{$p}category` c LEFT JOIN `{$p}category_description` cd ON (cd.category_id = c.category_id AND cd.language_id = '" . $lang . "') WHERE c.status = '1' AND c.category_id IN (" . implode(',', array_keys($counts)) . ")");

			foreach ($q->rows as $r) {
				$names[(int)$r['category_id']] = $r['name'];
				$parent_of[(int)$r['category_id']] = (int)$r['parent_id'];
			}

			$section = 0;

			if ($cat && isset($parent_of[$cat])) {
				$section = $parent_of[$cat] ? $parent_of[$cat] : $cat;
			}

			foreach ($names as $id => $name) {
				$is_top = empty($parent_of[$id]);

				if ($is_top || ($section && $parent_of[$id] == $section)) {
					$chips[] = array(
						'id'     => $id,
						'name'   => $name,
						'count'  => $counts[$id],
						'top'    => $is_top,
						'active' => ($id == $cat || ($is_top && $id == $section)),
						'href'   => $this->url->link('extension/module/vm_theme/car', $base . '&cat=' . $id)
					);
				}
			}

			usort($chips, function ($a, $b) {
				return ($b['top'] - $a['top']) ? $b['top'] - $a['top'] : $b['count'] - $a['count'];
			});
		}

		if ($cat && isset($counts[$cat])) {
			$where .= " AND p.product_id IN (SELECT p2c2.product_id FROM `{$p}product_to_category` p2c2 INNER JOIN `{$p}category_path` cp2 ON (cp2.category_id = p2c2.category_id) WHERE cp2.path_id = '" . $cat . "')";
		} else {
			$cat = 0;
		}

		$sort = isset($this->request->get['sort']) ? (string)$this->request->get['sort'] : 'p.sort_order';
		$order = (isset($this->request->get['order']) && strtoupper($this->request->get['order']) === 'DESC') ? 'DESC' : 'ASC';
		$page = isset($this->request->get['page']) ? max(1, (int)$this->request->get['page']) : 1;
		$limit = isset($this->request->get['limit']) ? min(100, max(1, (int)$this->request->get['limit'])) : 0;

		if (!$limit) {
			$limit = (int)$this->config->get('theme_' . $theme . '_product_limit');
			$limit = $limit > 0 ? $limit : 24;
		}

		$sorts = array('p.sort_order' => 'p.sort_order', 'pd.name' => 'LCASE(pd.name)', 'p.price' => 'p.price', 'p.date_added' => 'p.date_added');
		$sort_sql = isset($sorts[$sort]) ? $sorts[$sort] : 'p.sort_order';

		$tk = 'vm_cartotal.' . md5($where . '|' . (int)$this->config->get('config_store_id'));
		$total = $this->vmCacheGet($tk, 1800);

		if (!is_int($total)) {
			$total = (int)$this->db->query("SELECT COUNT(DISTINCT p.product_id) AS total" . $from . " WHERE " . $where)->row['total'];
			$this->vmCacheSet($tk, $total);
		}
		$ids = array();

		foreach ($this->db->query("SELECT DISTINCT p.product_id, p.quantity, p.sort_order, p.price, p.date_added, pd.name" . $from . " WHERE " . $where . " ORDER BY (p.quantity > 0) DESC, " . $sort_sql . " " . $order . ", LCASE(pd.name) ASC LIMIT " . (($page - 1) * $limit) . "," . $limit)->rows as $r) {
			$ids[] = (int)$r['product_id'];
		}

		$img_w = $this->config->get('theme_' . $theme . '_image_product_width');
		$img_h = $this->config->get('theme_' . $theme . '_image_product_height');
		$data['products'] = array();

		foreach ($ids as $product_id) {
			$r = $this->model_catalog_product->getProduct($product_id);

			if (!$r) {
				continue;
			}

			$price = ($this->customer->isLogged() || !$this->config->get('config_customer_price')) ? $this->currency->format($this->tax->calculate($r['price'], $r['tax_class_id'], $this->config->get('config_tax')), $this->session->data['currency']) : false;
			$special = (!is_null($r['special']) && (float)$r['special'] >= 0) ? $this->currency->format($this->tax->calculate($r['special'], $r['tax_class_id'], $this->config->get('config_tax')), $this->session->data['currency']) : false;

			$data['products'][] = array(
				'product_id'  => $r['product_id'],
				'thumb'       => $this->model_tool_image->resize($r['image'] ? $r['image'] : 'placeholder.png', $img_w, $img_h),
				'name'        => $r['name'],
				'description' => '',
				'price'       => $price,
				'special'     => $special,
				'tax'         => false,
				'minimum'     => $r['minimum'] > 0 ? $r['minimum'] : 1,
				'rating'      => $this->config->get('config_review_status') ? (int)$r['rating'] : false,
				'href'        => $this->url->link('product/product', 'product_id=' . $r['product_id'])
			);
		}

		$heading = sprintf($t['text_car_heading'], $info['label']);
		$cat_name = '';

		foreach ($chips as $c) {
			if ($c['id'] == $cat) {
				$cat_name = $c['name'];
			}
		}

		$this->document->setTitle(($cat_name ? $cat_name . ' — ' : '') . $heading . ' | ' . $this->config->get('config_name'));
		$this->document->setDescription(sprintf($t['text_car_meta'], $info['label']));

		$data['breadcrumbs'] = array(
			array('text' => $this->language->get('text_home'), 'href' => $this->url->link('common/home')),
			array('text' => $info['make'], 'href' => $this->url->link('extension/module/vm_theme/car', 'make_id=' . $make_id))
		);

		if ($model_id) {
			$data['breadcrumbs'][] = array('text' => $info['model'] . ($year ? ', ' . $year : ''), 'href' => $info['href']);
		}

		if ($cat_name) {
			$data['breadcrumbs'][] = array('text' => $cat_name, 'href' => $this->url->link('extension/module/vm_theme/car', $base . '&cat=' . $cat));
		}

		$data['heading_title'] = $cat_name ? $cat_name . ' — ' . $info['label'] : $heading;
		$data['thumb'] = '';
		$data['description'] = '';
		$data['categories'] = array();
		$data['vm_car_page'] = array(
			'label' => $info['label'],
			'total' => $total,
			'chips' => $chips,
			'all'   => $this->url->link('extension/module/vm_theme/car', $base),
			'cat'   => $cat,
			'model' => $model_id,
			'bar'   => $this->carBarHtml(true, $info['label'])
		);

		// a category is chosen: the usual filter panel (brand, price, stock, characteristics) with "only my car" on;
		// its links lead to the filtered category view, which keeps the car filter
		if ($cat && $model_id) {
			$cpath = implode('_', array_column($this->db->query("SELECT path_id FROM `{$p}category_path` WHERE category_id = '" . (int)$cat . "' ORDER BY level")->rows, 'path_id'));

			if ($cpath !== '') {
				$fsel = $this->filterSel();
				$fsel['car'] = 1;
				$data['vm_filters'] = $this->filterPanel($cat, $cpath, $fsel);
			}
		}

		$data['text_compare'] = sprintf($this->language->get('text_compare'), isset($this->session->data['compare']) ? count($this->session->data['compare']) : 0);
		$data['compare'] = $this->url->link('product/compare');

		$url = $base . ($cat ? '&cat=' . $cat : '');
		$data['sorts'] = array();

		foreach (array(array('p.sort_order', 'ASC', 'text_default'), array('pd.name', 'ASC', 'text_name_asc'), array('pd.name', 'DESC', 'text_name_desc'), array('p.price', 'ASC', 'text_price_asc'), array('p.price', 'DESC', 'text_price_desc')) as $s) {
			$data['sorts'][] = array('text' => $this->language->get($s[2]), 'value' => $s[0] . '-' . $s[1], 'href' => $this->url->link('extension/module/vm_theme/car', $url . '&sort=' . $s[0] . '&order=' . $s[1]));
		}

		$data['limits'] = array();

		foreach (array_unique(array($limit, 25, 50, 75, 100)) as $v) {
			$data['limits'][] = array('text' => $v, 'value' => $v, 'href' => $this->url->link('extension/module/vm_theme/car', $url . '&sort=' . $sort . '&order=' . $order . '&limit=' . $v));
		}

		$pagination = new Pagination();
		$pagination->total = $total;
		$pagination->page = $page;
		$pagination->limit = $limit;
		$pagination->url = $this->url->link('extension/module/vm_theme/car', $url . '&sort=' . $sort . '&order=' . $order . '&limit=' . $limit . '&page={page}');

		$data['pagination'] = $pagination->render();
		$data['results'] = sprintf($this->language->get('text_pagination'), $total ? (($page - 1) * $limit) + 1 : 0, ((($page - 1) * $limit) > ($total - $limit)) ? $total : ((($page - 1) * $limit) + $limit), $total, ceil($total / $limit));
		$data['sort'] = $sort;
		$data['order'] = $order;
		$data['limit'] = $limit;
		$data['text_empty'] = $t['text_car_empty'];
		$data['continue'] = $this->url->link('common/home');

		if ($page == 1) {
			$this->document->addLink($this->url->link('extension/module/vm_theme/car', $url), 'canonical');
		}

		$data['column_left'] = '';
		$data['column_right'] = '';
		$data['content_top'] = '';
		$data['content_bottom'] = '';
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		$this->response->setOutput($this->load->view('product/category', $data));
	}

	// ---------- leads: "buy in 1 click" and "parts by VIN" ----------

	private function leadsInstall() {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "vm_lead` (
			`lead_id` INT(11) NOT NULL AUTO_INCREMENT,
			`type` VARCHAR(8) NOT NULL DEFAULT 'vin',
			`vin` VARCHAR(32) NOT NULL DEFAULT '',
			`car` VARCHAR(255) NOT NULL DEFAULT '',
			`parts` TEXT NOT NULL,
			`name` VARCHAR(64) NOT NULL DEFAULT '',
			`phone` VARCHAR(32) NOT NULL DEFAULT '',
			`order_id` INT(11) NOT NULL DEFAULT '0',
			`ip` VARCHAR(45) NOT NULL DEFAULT '',
			`done` TINYINT(1) NOT NULL DEFAULT '0',
			`date_added` DATETIME NOT NULL,
			PRIMARY KEY (`lead_id`), KEY `ip_date` (`ip`, `date_added`)
		) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
	}

	private static function cleanPhone($phone) {
		$d = preg_replace('/\D/', '', (string)$phone);

		if (strlen($d) == 10 && $d[0] === '0') {
			$d = '38' . $d;
		}

		return (strlen($d) >= 11 && strlen($d) <= 13) ? '+' . $d : '';
	}

	private static function clip($s, $n) {
		$s = trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string)$s, ENT_QUOTES, 'UTF-8'))));

		return mb_substr($s, 0, $n, 'UTF-8');
	}

	// a form token in the session + a honeypot field + max 10 leads per IP per hour
	private function leadToken() {
		if (empty($this->session->data['vm_lead_token'])) {
			$this->session->data['vm_lead_token'] = bin2hex(function_exists('random_bytes') ? random_bytes(12) : md5(uniqid('', true), true));
		}

		return $this->session->data['vm_lead_token'];
	}

	private function leadGuard() {
		$t = $this->texts();
		$post = $this->request->post;

		if ($this->request->server['REQUEST_METHOD'] !== 'POST' || empty($post['token']) || empty($this->session->data['vm_lead_token']) || !hash_equals($this->session->data['vm_lead_token'], (string)$post['token'])) {
			return $t['text_lead_expired'];
		}

		if (!empty($post['website'])) {
			return $t['text_lead_expired']; // honeypot filled: a bot
		}

		$this->leadsInstall();
		$ip = mb_substr((string)$this->request->server['REMOTE_ADDR'], 0, 45);
		$n = (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . DB_PREFIX . "vm_lead` WHERE ip = '" . $this->db->escape($ip) . "' AND date_added > DATE_SUB(NOW(), INTERVAL 1 HOUR)")->row['n'];

		return $n >= 10 ? $t['text_lead_limit'] : '';
	}

	private function leadSave($type, $vin, $car, $parts, $name, $phone, $order_id = 0) {
		$this->db->query("INSERT INTO `" . DB_PREFIX . "vm_lead` SET type = '" . $this->db->escape($type) . "', vin = '" . $this->db->escape($vin) . "', car = '" . $this->db->escape($car) . "',
			parts = '" . $this->db->escape($parts) . "', name = '" . $this->db->escape($name) . "', phone = '" . $this->db->escape($phone) . "', order_id = '" . (int)$order_id . "',
			ip = '" . $this->db->escape(mb_substr((string)$this->request->server['REMOTE_ADDR'], 0, 45)) . "', date_added = NOW()");

		return (int)$this->db->getLastId();
	}

	// notify the shop: Telegram (bot token + chat id in the theme settings) and e-mail
	private function leadNotify($subject, $lines) {
		$text = $subject . "\n" . implode("\n", array_filter($lines, 'strlen'));
		$token = trim((string)$this->config->get('module_vm_theme_tg_token'));
		$chat = trim((string)$this->config->get('module_vm_theme_tg_chat'));

		if ($token !== '' && $chat !== '' && preg_match('/^\d+:[\w-]+$/', $token) && function_exists('curl_init')) {
			$ch = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
			curl_setopt_array($ch, array(
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => http_build_query(array('chat_id' => $chat, 'text' => $text, 'disable_web_page_preview' => 1)),
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => 4,
				CURLOPT_TIMEOUT        => 6,
				CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS
			));
			curl_exec($ch);
			curl_close($ch);
		}

		if (!$this->config->get('module_vm_theme_lead_mail_off') && $this->config->get('config_email')) {
			try {
				$mail = new Mail($this->config->get('config_mail_engine'));
				$mail->parameter = $this->config->get('config_mail_parameter');
				$mail->smtp_hostname = $this->config->get('config_mail_smtp_hostname');
				$mail->smtp_username = $this->config->get('config_mail_smtp_username');
				$mail->smtp_password = html_entity_decode($this->config->get('config_mail_smtp_password'), ENT_QUOTES, 'UTF-8');
				$mail->smtp_port = $this->config->get('config_mail_smtp_port');
				$mail->smtp_timeout = $this->config->get('config_mail_smtp_timeout');
				$mail->setTo($this->config->get('config_email'));
				$mail->setFrom($this->config->get('config_email'));
				$mail->setSender(html_entity_decode($this->config->get('config_name'), ENT_QUOTES, 'UTF-8'));
				$mail->setSubject($subject);
				$mail->setText($text);
				$mail->send();
			} catch (\Exception $e) {
				$this->log->write('vm_theme lead mail: ' . $e->getMessage());
			}
		}
	}

	private function leadOut($a) {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput(json_encode($a, JSON_UNESCAPED_UNICODE));
	}

	// "Buy in 1 click": phone only, creates a normal order the manager confirms by phone
	public function quick() {
		$t = $this->texts();

		if ($err = $this->leadGuard()) {
			return $this->leadOut(array('error' => $err));
		}

		$post = $this->request->post;
		$phone = self::cleanPhone(isset($post['phone']) ? $post['phone'] : '');
		$name = self::clip(isset($post['name']) ? $post['name'] : '', 64);
		$qty = max(1, min(999, (int)(isset($post['quantity']) ? $post['quantity'] : 1)));

		if ($phone === '') {
			return $this->leadOut(array('error' => $t['text_lead_phone']));
		}

		$this->load->model('catalog/product');
		$p = $this->model_catalog_product->getProduct(isset($post['product_id']) ? (int)$post['product_id'] : 0);

		if (!$p) {
			return $this->leadOut(array('error' => $t['text_lead_expired']));
		}

		$qty = max($qty, (int)$p['minimum']);
		$unit = (float)((float)$p['special'] ? $p['special'] : (!empty($p['discount']) ? $p['discount'] : $p['price']));
		$tax = $this->tax->getTax($unit, $p['tax_class_id']);
		$total = ($unit + $tax) * $qty;
		$cur = isset($this->session->data['currency']) ? $this->session->data['currency'] : $this->config->get('config_currency');
		$parts = explode(' ', $name, 2);
		$customer_id = $this->customer->isLogged() ? (int)$this->customer->getId() : 0;

		$order = array(
			'invoice_prefix' => $this->config->get('config_invoice_prefix'),
			'store_id' => (int)$this->config->get('config_store_id'),
			'store_name' => $this->config->get('config_name'),
			'store_url' => $this->config->get('config_url') ? $this->config->get('config_url') : HTTP_SERVER,
			'customer_id' => $customer_id,
			'customer_group_id' => $customer_id ? (int)$this->customer->getGroupId() : (int)$this->config->get('config_customer_group_id'),
			'firstname' => $parts[0] !== '' ? $parts[0] : $t['text_quick_name'],
			'lastname' => isset($parts[1]) ? $parts[1] : '',
			'email' => $customer_id ? $this->customer->getEmail() : 'quick@' . preg_replace('/^www\./', '', (string)parse_url(HTTP_SERVER, PHP_URL_HOST)),
			'telephone' => $phone,
			'custom_field' => array(),
			'payment_firstname' => $parts[0], 'payment_lastname' => isset($parts[1]) ? $parts[1] : '', 'payment_company' => '', 'payment_address_1' => '', 'payment_address_2' => '',
			'payment_city' => '', 'payment_postcode' => '', 'payment_country' => '', 'payment_country_id' => 0, 'payment_zone' => '', 'payment_zone_id' => 0,
			'payment_address_format' => '', 'payment_custom_field' => array(),
			'payment_method' => $t['text_quick_payment'], 'payment_code' => 'cod',
			'shipping_firstname' => $parts[0], 'shipping_lastname' => isset($parts[1]) ? $parts[1] : '', 'shipping_company' => '', 'shipping_address_1' => '', 'shipping_address_2' => '',
			'shipping_city' => '', 'shipping_postcode' => '', 'shipping_country' => '', 'shipping_country_id' => 0, 'shipping_zone' => '', 'shipping_zone_id' => 0,
			'shipping_address_format' => '', 'shipping_custom_field' => array(),
			'shipping_method' => $t['text_quick_shipping'], 'shipping_code' => 'vm_quick.vm_quick',
			'products' => array(array(
				'product_id' => (int)$p['product_id'], 'name' => $p['name'], 'model' => $p['model'], 'option' => array(), 'download' => array(),
				'quantity' => $qty, 'subtract' => (int)$p['subtract'], 'price' => $unit, 'total' => $unit * $qty, 'tax' => $tax, 'reward' => 0
			)),
			'vouchers' => array(),
			'comment' => $t['text_quick_comment'],
			'total' => $total,
			'affiliate_id' => 0, 'commission' => 0, 'marketing_id' => 0, 'tracking' => '',
			'language_id' => (int)$this->config->get('config_language_id'),
			'currency_id' => (int)$this->currency->getId($cur), 'currency_code' => $cur, 'currency_value' => $this->currency->getValue($cur),
			'ip' => (string)$this->request->server['REMOTE_ADDR'],
			'forwarded_ip' => '',
			'user_agent' => isset($this->request->server['HTTP_USER_AGENT']) ? mb_substr($this->request->server['HTTP_USER_AGENT'], 0, 255) : '',
			'accept_language' => isset($this->request->server['HTTP_ACCEPT_LANGUAGE']) ? mb_substr($this->request->server['HTTP_ACCEPT_LANGUAGE'], 0, 255) : '',
			'totals' => array(
				array('code' => 'sub_total', 'title' => $t['text_quick_subtotal'], 'value' => $unit * $qty, 'sort_order' => 1),
				array('code' => 'total', 'title' => $t['text_quick_total'], 'value' => $total, 'sort_order' => 9)
			)
		);

		if ($tax > 0) {
			array_splice($order['totals'], 1, 0, array(array('code' => 'tax', 'title' => $this->language->get('text_tax') !== 'text_tax' ? $this->language->get('text_tax') : 'Tax', 'value' => $tax * $qty, 'sort_order' => 5)));
		}

		$this->load->model('checkout/order');
		$order_id = (int)$this->model_checkout_order->addOrder($order);
		$this->model_checkout_order->addOrderHistory($order_id, (int)$this->config->get('config_order_status_id'), $t['text_quick_comment']);
		$this->leadSave('quick', '', '', $qty . ' × ' . $p['model'] . ' ' . $p['name'], $name, $phone, $order_id);

		$this->leadNotify(sprintf($t['text_quick_subject'], $order_id), array(
			$p['name'] . ' (' . $p['model'] . ') × ' . $qty,
			$t['text_quick_total'] . ': ' . $this->currency->format($total, $cur),
			$phone . ($name !== '' ? ' — ' . $name : ''),
			$this->url->link('product/product', 'product_id=' . (int)$p['product_id'])
		));

		return $this->leadOut(array('success' => sprintf($t['text_quick_done'], $order_id)));
	}

	// "Parts by VIN": the page (GET) and the request (POST)
	public function vin() {
		$t = $this->texts();

		if ($this->request->server['REQUEST_METHOD'] === 'POST') {
			if ($err = $this->leadGuard()) {
				return $this->leadOut(array('error' => $err));
			}

			$post = $this->request->post;
			$vin = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)(isset($post['vin']) ? $post['vin'] : '')));
			$car = self::clip(isset($post['car']) ? $post['car'] : '', 200);
			$parts = self::clip(isset($post['parts']) ? $post['parts'] : '', 2000);
			$name = self::clip(isset($post['name']) ? $post['name'] : '', 64);
			$phone = self::cleanPhone(isset($post['phone']) ? $post['phone'] : '');
			$errors = array();

			if ($vin !== '' && (strlen($vin) != 17 || preg_match('/[IOQ]/', $vin))) {
				$errors['vin'] = $t['text_vin_bad'];
			}

			if ($vin === '' && mb_strlen($car, 'UTF-8') < 3) {
				$errors['vin'] = $t['text_vin_need'];
			}

			if (mb_strlen($parts, 'UTF-8') < 2) {
				$errors['parts'] = $t['text_vin_parts_need'];
			}

			if ($phone === '') {
				$errors['phone'] = $t['text_lead_phone'];
			}

			if ($errors) {
				return $this->leadOut(array('errors' => $errors));
			}

			$id = $this->leadSave('vin', $vin, $car, $parts, $name, $phone);
			$this->leadNotify(sprintf($t['text_vin_subject'], $id), array(
				$vin !== '' ? 'VIN: ' . $vin : '',
				$car !== '' ? $t['text_vin_car'] . ': ' . $car : '',
				$t['text_vin_parts'] . ': ' . $parts,
				$phone . ($name !== '' ? ' — ' . $name : '')
			));

			return $this->leadOut(array('success' => $t['text_vin_done']));
		}

		$this->document->setTitle($t['text_vin_title']);
		$this->document->setDescription($t['text_vin_meta']);
		$this->document->addLink($this->url->link('extension/module/vm_theme/vin'), 'canonical');

		$g = $this->vmTablesExist() ? $this->garage() : false;
		$data = array(
			'vm_t'        => $t,
			'vm'          => $this->settings(),
			'token'       => $this->leadToken(),
			'action'      => $this->url->link('extension/module/vm_theme/vin'),
			'car'         => $g ? trim($g['make'] . ' ' . $g['model'] . (!empty($g['year']) ? ' ' . $g['year'] : '')) : '',
			'breadcrumbs' => array(
				array('text' => $this->language->get('text_home'), 'href' => $this->url->link('common/home')),
				array('text' => $t['text_vin_title'], 'href' => $this->url->link('extension/module/vm_theme/vin'))
			),
			'column_left' => '', 'column_right' => '', 'content_top' => '', 'content_bottom' => '',
			'footer'      => $this->load->controller('common/footer'),
			'header'      => $this->load->controller('common/header')
		);

		$this->response->setOutput($this->load->view('extension/module/vm_vin', $data));
	}

	// schema.org Product + BreadcrumbList for search engines (price, stock, brand, article)
	private function productLd(&$data) {
		$this->load->model('catalog/product');
		$p = $this->model_catalog_product->getProduct((int)$data['product_id']);

		if (!$p) {
			return;
		}

		$unit = (float)((float)$p['special'] ? $p['special'] : $p['price']);
		$price = $this->tax->calculate($unit, $p['tax_class_id'], $this->config->get('config_tax'));
		$cur = $this->config->get('config_currency');
		$url = $this->url->link('product/product', 'product_id=' . (int)$p['product_id']);
		$img = array();

		if ($p['image'] && is_file(DIR_IMAGE . $p['image'])) {
			$img[] = ($this->isSecure() ? HTTPS_SERVER : HTTP_SERVER) . 'image/' . self::urlPath($p['image']);
		}

		$desc = self::clip($p['meta_description'] !== '' ? $p['meta_description'] : $p['description'], 300);
		$ld = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Product',
			'name'     => html_entity_decode($p['name'], ENT_QUOTES, 'UTF-8'),
			'sku'      => html_entity_decode($p['model'], ENT_QUOTES, 'UTF-8'),
			'mpn'      => html_entity_decode($p['mpn'] !== '' ? $p['mpn'] : $p['model'], ENT_QUOTES, 'UTF-8'),
			'url'      => str_replace('&amp;', '&', $url),
			'offers'   => array(
				'@type'         => 'Offer',
				'url'           => str_replace('&amp;', '&', $url),
				'priceCurrency' => $cur,
				'price'         => number_format($this->currency->format($price, $cur, '', false), 2, '.', ''),
				'availability'  => 'https://schema.org/' . ((int)$p['quantity'] > 0 ? 'InStock' : 'BackOrder'),
				'itemCondition' => 'https://schema.org/NewCondition',
				'seller'        => array('@type' => 'Organization', 'name' => html_entity_decode($this->config->get('config_name'), ENT_QUOTES, 'UTF-8'))
			)
		);

		if ($img) {
			$ld['image'] = $img;
		}

		if ($desc !== '') {
			$ld['description'] = $desc;
		}

		if (!empty($p['manufacturer'])) {
			$ld['brand'] = array('@type' => 'Brand', 'name' => html_entity_decode($p['manufacturer'], ENT_QUOTES, 'UTF-8'));
		}

		if ($p['ean'] !== '' && preg_match('/^\d{8,14}$/', $p['ean'])) {
			$ld['gtin'] = $p['ean'];
		}

		if (!empty($p['reviews']) && (float)$p['rating'] > 0) {
			$ld['aggregateRating'] = array('@type' => 'AggregateRating', 'ratingValue' => (float)$p['rating'], 'reviewCount' => (int)$p['reviews']);
		}

		$out = array($ld);

		if (!empty($data['breadcrumbs']) && count($data['breadcrumbs']) > 1) {
			$items = array();

			foreach (array_values($data['breadcrumbs']) as $i => $b) {
				$items[] = array('@type' => 'ListItem', 'position' => $i + 1, 'name' => self::clip($b['text'], 120) !== '' ? self::clip($b['text'], 120) : $this->config->get('config_name'), 'item' => str_replace('&amp;', '&', $b['href']));
			}

			$out[] = array('@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items);
		}

		// JSON inside <script>: escape "<" so no text can close the tag
		$data['vm_ld'] = str_replace(array('<', '>'), array('<', '>'), json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		$data['vm_lead_token'] = $this->leadToken();
		$data['vm_quick_url'] = $this->url->link('extension/module/vm_theme/quick');
	}

	// ================================================================ search (1.9.1)
	// The stock OpenCart search only does LIKE on the name and the exact model, so "170381" does not find
	// "SACHS 170 381", "ADM-52349" finds nothing and "масляний фільтр" misses "Фільтр оливи".
	// These before-events answer getProducts/getTotalProducts for the search page instead:
	// article without spaces/dashes (and Cyrillic look-alike letters), OE numbers, article prefix,
	// then words with stems and synonyms in the name, brand or code. Best matches and stock first.

	private static $syn = array(
		array('масл', 'олив', 'мастил'), array('палив', 'топлив', 'дизел'), array('повітр', 'воздуш'),
		array('салон'), array('гальм', 'тормоз'), array('колод'), array('фільтр', 'фильтр'),
		array('свіч', 'свеч'), array('ремен', 'ремін', 'ремн'), array('зчепл', 'сцепл'),
		array('охолод', 'охлажд'), array('помп', 'водян'), array('підшипн', 'подшипн'),
		array('склоочис', 'двірн', 'дворн', 'щітк', 'щетк'), array('ламп'), array('акумул', 'аккумул'),
		array('стійк', 'стойк'), array('кермов', 'рульов'), array('шаров', 'кульов'), array('сайлент'),
		array('амортиз'), array('грм', 'газорозпод'), array('опор'), array('пильн', 'пыльн', 'пильов'),
		array('датч'), array('прокладк'), array('сальн'), array('термостат'), array('радіат', 'радиат'),
		array('глушн', 'вихлоп', 'выхлоп'), array('стартер'), array('генерат'), array('котуш', 'катуш'),
		array('форсун', 'інжект', 'инжект'), array('важіл', 'важел', 'рычаг'), array('тяг'), array('наконечн'),
		array('диск'), array('барабан'), array('трос'), array('шрус', 'шарнір', 'шарнир'), array('пружин'),
		array('стабіл', 'стабил'), array('втулк'), array('шланг', 'патруб'), array('кондиц'), array('дзеркал', 'зеркал'),
		array('фар'), array('ліхтар', 'фонар')
	);

	private static function searchKey($s) {
		// Cyrillic letters that look like Latin ones, typed by mistake in an article
		$s = strtr(mb_strtoupper((string)$s, 'UTF-8'), array('А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X', 'І' => 'I', 'У' => 'Y'));

		return self::partKey($s);
	}

	private static function wordVariants($w) {
		$w = mb_strtolower($w, 'UTF-8');

		foreach (self::$syn as $g) {
			foreach ($g as $stem) {
				if (mb_strpos($w, $stem, 0, 'UTF-8') === 0) {
					return $g;
				}
			}
		}

		if (mb_strlen($w, 'UTF-8') > 4) {
			$st = preg_replace('/(ого|ому|ими|ами|ові|ями|ях|ах|ий|ій|ой|ая|яя|ое|ее|ые|ие|ої|ей|ів|ов|ам|ям|і|и|а|я|у|ю|е|о|ь|й|ї|є)$/u', '', $w);

			if (mb_strlen($st, 'UTF-8') >= 3) {
				$w = $st;
			}
		}

		return array($w);
	}

	// one AND-ed condition per word; each word may match the name, the brand or the code in any of its forms
	private function wordCond($words) {
		$and = array();

		foreach ($words as $w) {
			$or = array();

			foreach (self::wordVariants($w) as $v) {
				$e = $this->db->escape(addcslashes($v, '%_\\'));
				$or[] = "pd.name LIKE '%" . $e . "%'";
				$or[] = "m.name LIKE '" . $e . "%'";
				$or[] = "p.model LIKE '" . $e . "%'";
			}

			$and[] = '(' . implode(' OR ', $or) . ')';
		}

		return implode(' AND ', $and);
	}

	// product_id => score for the query (no store/status filters yet)
	private function searchScores($q) {
		$p = DB_PREFIX;
		$score = array();
		$put = function ($rows, $sc) use (&$score) {
			foreach ($rows as $r) {
				$id = (int)$r['product_id'];

				if (!isset($score[$id]) || $score[$id] < $sc) {
					$score[$id] = $sc;
				}
			}
		};
		$tokens = array_values(array_filter(preg_split('/[\s,;]+/u', $q), 'strlen'));
		$key = self::searchKey($q);
		$has_item = $this->hasTable('vm_catalog_item');
		$has_oe = $this->hasTable('vm_catalog_oe');
		$artlike = function ($t) {
			return preg_match('/\d/u', $t) && strlen(self::searchKey($t)) >= 3;
		};

		// 1. the whole query as an article / OE number ("170 381", "ADM-52349", "0 986 452 041")
		if (strlen($key) >= 3 && preg_match('/\d/', $key)) {
			$ek = $this->db->escape($key);

			if ($has_item) {
				$put($this->db->query("SELECT product_id FROM `{$p}vm_catalog_item` WHERE art_key = '" . $ek . "' LIMIT 200")->rows, 100);
			}

			$put($this->db->query("SELECT product_id FROM `{$p}product` WHERE model = '" . $this->db->escape($q) . "' OR sku = '" . $this->db->escape($q) . "' OR mpn = '" . $this->db->escape($q) . "' LIMIT 200")->rows, 100);

			if ($has_oe && strlen($key) >= 4) {
				// a number listed by hundreds of unrelated products is a broken feed value, not a cross
				$oe_rows = $this->db->query("SELECT product_id FROM `{$p}vm_catalog_oe` WHERE oe_key = '" . $ek . "' LIMIT 151")->rows;

				if (count($oe_rows) <= 150) {
					$put($oe_rows, 70);
				}
			}

			if ($has_item && strlen($key) >= 5) {
				$put($this->db->query("SELECT product_id FROM `{$p}vm_catalog_item` WHERE art_key LIKE '" . $this->db->escape(addcslashes($key, '%_\\')) . "%' LIMIT 200")->rows, 50);
			}
		}

		// 2. "bosch 0986452041", "фільтр 1109AY": an article token next to words
		if (count($tokens) > 1 && $has_item) {
			$words = array();
			$arts = array();

			foreach ($tokens as $t) {
				if ($artlike($t)) {
					$arts[] = "'" . $this->db->escape(self::searchKey($t)) . "'";
				} else {
					$words[] = $t;
				}
			}

			if ($arts && $words) {
				$put($this->db->query("SELECT DISTINCT i.product_id FROM `{$p}vm_catalog_item` i JOIN `{$p}product` p ON (p.product_id = i.product_id)
					LEFT JOIN `{$p}product_description` pd ON (pd.product_id = p.product_id AND pd.language_id = '" . (int)$this->config->get('config_language_id') . "')
					LEFT JOIN `{$p}manufacturer` m ON (m.manufacturer_id = p.manufacturer_id)
					WHERE i.art_key IN (" . implode(',', $arts) . ") AND " . $this->wordCond($words) . " LIMIT 200")->rows, 95);
				$put($this->db->query("SELECT product_id FROM `{$p}vm_catalog_item` WHERE art_key IN (" . implode(',', $arts) . ") LIMIT 200")->rows, 80);
			}
		}

		// 3. words in the name / brand / code, with stems and synonyms. Only real words take part (tokens with
		// digits are articles, handled above); a query that found its article is not padded with word matches.
		$words = array_values(array_slice(array_filter($tokens, function ($t) {
			return mb_strlen($t, 'UTF-8') >= 2 && !preg_match('/\d/u', $t);
		}), 0, 6));

		if ($words && max(array_merge(array(0), $score)) < 70) {
			$lang = (int)$this->config->get('config_language_id');
			$first = self::wordVariants($words[0]);
			$starts = array();

			foreach ($first as $v) {
				$starts[] = "pd.name LIKE '" . $this->db->escape(addcslashes($v, '%_\\')) . "%'";
			}

			foreach ($this->db->query("SELECT p.product_id, (" . implode(' OR ', $starts) . ") AS st FROM `{$p}product` p
				JOIN `{$p}product_description` pd ON (pd.product_id = p.product_id AND pd.language_id = '" . $lang . "')
				LEFT JOIN `{$p}manufacturer` m ON (m.manufacturer_id = p.manufacturer_id)
				WHERE p.status = '1' AND " . $this->wordCond($words) . " ORDER BY st DESC, p.quantity > 0 DESC LIMIT 3000")->rows as $r) {
				$sc = $r['st'] ? 40 : 30;
				$id = (int)$r['product_id'];

				if (!isset($score[$id]) || $score[$id] < $sc) {
					$score[$id] = $sc;
				}
			}
		}

		return $score;
	}

	// the ordered product ids for a search request, cached for 10 minutes
	private function searchIds($args) {
		$q = trim(html_entity_decode((string)(!empty($args['filter_name']) ? $args['filter_name'] : (!empty($args['filter_tag']) ? $args['filter_tag'] : '')), ENT_QUOTES, 'UTF-8'));

		if ($q === '' || mb_strlen($q, 'UTF-8') > 100) {
			return null;
		}

		$sort = isset($args['sort']) ? (string)$args['sort'] : '';
		$order = (isset($args['order']) && strtoupper($args['order']) === 'DESC') ? 'DESC' : 'ASC';
		$cat = !empty($args['filter_category_id']) ? (int)$args['filter_category_id'] : 0;
		$sub = !empty($args['filter_sub_category']);
		$ck = 'vm_search.' . md5(mb_strtolower($q, 'UTF-8') . '|' . $sort . '|' . $order . '|' . $cat . '|' . (int)$sub . '|' . (int)$this->config->get('config_store_id') . '|' . (int)$this->config->get('config_customer_group_id') . '|' . (int)$this->config->get('config_language_id'));
		$hit = $this->vmCacheGet($ck, 600);

		if (is_array($hit)) {
			return $hit;
		}

		$score = $this->searchScores($q);
		$ids = array();

		if ($score) {
			$p = DB_PREFIX;
			$where = "p.product_id IN (" . implode(',', array_keys($score)) . ") AND p.status = '1' AND p.date_available <= NOW()
				AND p.product_id IN (SELECT p2s.product_id FROM `{$p}product_to_store` p2s WHERE p2s.store_id = '" . (int)$this->config->get('config_store_id') . "')";

			if ($cat) {
				$where .= $sub ? " AND p.product_id IN (SELECT p2c.product_id FROM `{$p}product_to_category` p2c JOIN `{$p}category_path` cp ON (cp.category_id = p2c.category_id) WHERE cp.path_id = '" . $cat . "')"
					: " AND p.product_id IN (SELECT p2c.product_id FROM `{$p}product_to_category` p2c WHERE p2c.category_id = '" . $cat . "')";
			}

			$rows = $this->db->query("SELECT p.product_id, p.quantity, p.model, pd.name,
					COALESCE((SELECT ps.price FROM `{$p}product_special` ps WHERE ps.product_id = p.product_id AND ps.customer_group_id = '" . (int)$this->config->get('config_customer_group_id') . "' AND ((ps.date_start = '0000-00-00' OR ps.date_start < NOW()) AND (ps.date_end = '0000-00-00' OR ps.date_end > NOW())) ORDER BY ps.priority ASC, ps.price ASC LIMIT 1), p.price) AS price
				FROM `{$p}product` p LEFT JOIN `{$p}product_description` pd ON (pd.product_id = p.product_id AND pd.language_id = '" . (int)$this->config->get('config_language_id') . "')
				WHERE " . $where)->rows;

			$dir = $order === 'DESC' ? -1 : 1;
			usort($rows, function ($a, $b) use ($score, $sort, $dir) {
				if ($sort === 'p.price') {
					$c = (float)$a['price'] <=> (float)$b['price'];
				} elseif ($sort === 'pd.name') {
					$c = strcmp((string)$a['name'], (string)$b['name']);
				} elseif ($sort === 'p.model') {
					$c = strcmp((string)$a['model'], (string)$b['model']);
				} else {
					// relevance: best match, in stock, cheaper
					$c = $score[(int)$b['product_id']] <=> $score[(int)$a['product_id']];

					if (!$c) {
						$c = ((int)$b['quantity'] > 0) <=> ((int)$a['quantity'] > 0);
					}

					if (!$c) {
						$c = (float)$a['price'] <=> (float)$b['price'];
					}

					return $c;
				}

				return $c * $dir;
			});

			foreach ($rows as $r) {
				$ids[] = (int)$r['product_id'];
			}
		}

		$this->vmCacheSet($ck, $ids);

		return $ids;
	}

	private function searchActive(&$args) {
		return $this->active() && isset($this->request->get['route']) && $this->request->get['route'] === 'product/search'
			&& is_array($args) && isset($args[0]) && is_array($args[0]) && (!empty($args[0]['filter_name']) || !empty($args[0]['filter_tag']));
	}

	// event: catalog/model/catalog/product/getTotalProducts/before
	public function searchTotal(&$route, &$args) {
		if (!$this->searchActive($args)) {
			return null;
		}

		$ids = $this->searchIds($args[0]);

		if ($ids === null) {
			return null;
		}

		self::$searchDone = true;

		return count($ids) ? count($ids) : null;
	}

	// event: catalog/model/catalog/product/getProducts/before
	public function searchProducts(&$route, &$args) {
		if (!$this->searchActive($args)) {
			return null;
		}

		$ids = $this->searchIds($args[0]);

		if (!$ids) {
			return null;
		}

		self::$searchDone = true;
		$start = max(0, (int)(isset($args[0]['start']) ? $args[0]['start'] : 0));
		$limit = max(1, (int)(isset($args[0]['limit']) ? $args[0]['limit'] : 20));
		$out = array();
		$this->load->model('catalog/product');

		foreach (array_slice($ids, $start, $limit) as $id) {
			$row = $this->model_catalog_product->getProduct($id);

			if ($row) {
				$out[$id] = $row;
			}
		}

		return $out ? $out : null;
	}

	private static $searchDone = false;

	// Open Graph tags for every page (link previews in Viber/Telegram/Facebook), a home meta description when
	// the store has none, and Organization + WebSite (site search) markup on the home page
	private static $ogImage = '';

	// image paths with spaces, brackets or Cyrillic letters, encoded segment by segment for a valid URL
	private static function urlPath($path) {
		return implode('/', array_map('rawurlencode', explode('/', (string)$path)));
	}

	private function headSeo(&$data) {
		$t = $this->texts();
		$route = isset($this->request->get['route']) ? (string)$this->request->get['route'] : 'common/home';
		$home = $route === '' || $route === 'common/home';
		$base = $this->isSecure() ? HTTPS_SERVER : HTTP_SERVER;
		$name = html_entity_decode((string)$this->config->get('config_name'), ENT_QUOTES, 'UTF-8');

		if ($home && trim((string)$data['description']) === '') {
			$data['description'] = htmlspecialchars($t['text_home_meta'], ENT_QUOTES, 'UTF-8');
		}

		$url = '';

		foreach ($this->document->getLinks() as $l) {
			if ($l['rel'] === 'canonical') {
				$url = $l['href'];
			}
		}

		if ($url === '') {
			$url = $home ? $base : $base . ltrim((string)$this->request->server['REQUEST_URI'], '/');
		}

		$logo = is_file(DIR_IMAGE . $this->config->get('config_logo')) ? $base . 'image/' . self::urlPath($this->config->get('config_logo')) : '';
		$img = self::$ogImage !== '' ? self::$ogImage : $logo;
		$data['vm_og'] = array(
			'type'  => self::$ogImage !== '' ? 'product' : 'website',
			'title' => $data['title'],
			'desc'  => $data['description'],
			'url'   => htmlspecialchars(str_replace('&amp;', '&', $url), ENT_QUOTES, 'UTF-8'),
			'image' => htmlspecialchars($img, ENT_QUOTES, 'UTF-8'),
			'site'  => htmlspecialchars($name, ENT_QUOTES, 'UTF-8')
		);
		$data['vm_home_ld'] = '';

		if ($home) {
			$org = array('@context' => 'https://schema.org', '@type' => 'AutoPartsStore', 'name' => $name, 'url' => $base);

			if ($logo) {
				$org['logo'] = $logo;
				$org['image'] = $logo;
			}

			if ($this->config->get('config_telephone')) {
				$org['telephone'] = (string)$this->config->get('config_telephone');
			}

			$addr = trim(strip_tags(html_entity_decode((string)$this->config->get('config_address'), ENT_QUOTES, 'UTF-8')));

			if ($addr !== '') {
				$org['address'] = array('@type' => 'PostalAddress', 'streetAddress' => preg_replace('/\s+/u', ' ', $addr), 'addressCountry' => 'UA');
			}

			$site = array('@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => $name, 'url' => $base,
				'potentialAction' => array('@type' => 'SearchAction', 'target' => str_replace(array('&amp;', 'QQQ'), array('&', '{search_term_string}'), $this->url->link('product/search', 'search=QQQ')), 'query-input' => 'required name=search_term_string'));
			$data['vm_home_ld'] = str_replace(array('<', '>'), array('<', '>'), json_encode(array($org, $site), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		}
	}

	// ================================================================ Google (1.9.1)

	// XML sitemap: index.php?route=extension/module/vm_theme/sitemap is the index, &part=... the files.
	// Products go 10 000 per file; car landing pages (make, make+model) and categories in their own files.
	public function sitemap() {
		$p = DB_PREFIX;
		$store = (int)$this->config->get('config_store_id');
		$part = isset($this->request->get['part']) ? preg_replace('/[^a-z0-9]/', '', (string)$this->request->get['part']) : '';
		$per = 10000;
		$ck = 'vm_sitemap.' . $store . '.' . (int)$this->config->get('config_language_id') . '.' . (int)$this->config->get('config_seo_url') . '.' . ($part !== '' ? $part : 'index');
		$xml = $this->vmCacheGet($ck, 43200);

		if (!is_string($xml)) {
			$active = "p.status = '1' AND p.date_available <= NOW() AND p.product_id IN (SELECT p2s.product_id FROM `{$p}product_to_store` p2s WHERE p2s.store_id = '" . $store . "')";
			$loc = function ($u) {
				return '<url><loc>' . htmlspecialchars(str_replace('&amp;', '&', $u), ENT_XML1, 'UTF-8') . '</loc></url>';
			};
			$body = array();

			if ($part === '') {
				$total = (int)$this->db->query("SELECT COUNT(*) AS n FROM `{$p}product` p WHERE " . $active)->row['n'];
				$parts = array('pages');

				for ($i = 1; $i <= max(1, (int)ceil($total / $per)); $i++) {
					$parts[] = 'p' . $i;
				}

				if ($this->vmTablesExist()) {
					$parts[] = 'cars';
				}

				foreach ($parts as $x) {
					$body[] = '<sitemap><loc>' . htmlspecialchars(str_replace('&amp;', '&', $this->url->link('extension/module/vm_theme/sitemap', 'part=' . $x)), ENT_XML1, 'UTF-8') . '</loc></sitemap>';
				}

				$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode('', $body) . '</sitemapindex>';
			} else {
				if ($part === 'pages') {
					$body[] = $loc($this->url->link('common/home'));
					$body[] = $loc($this->url->link('extension/module/vm_theme/vin'));

					foreach ($this->db->query("SELECT c.category_id FROM `{$p}category` c JOIN `{$p}category_to_store` c2s ON (c2s.category_id = c.category_id AND c2s.store_id = '" . $store . "') WHERE c.status = '1' ORDER BY c.parent_id, c.sort_order")->rows as $r) {
						$path = implode('_', array_column($this->db->query("SELECT path_id FROM `{$p}category_path` WHERE category_id = '" . (int)$r['category_id'] . "' ORDER BY level")->rows, 'path_id'));
						$body[] = $loc($this->url->link('product/category', 'path=' . $path));
					}

					foreach ($this->db->query("SELECT m.manufacturer_id FROM `{$p}manufacturer` m JOIN `{$p}manufacturer_to_store` m2s ON (m2s.manufacturer_id = m.manufacturer_id AND m2s.store_id = '" . $store . "')")->rows as $r) {
						$body[] = $loc($this->url->link('product/manufacturer/info', 'manufacturer_id=' . (int)$r['manufacturer_id']));
					}

					foreach ($this->db->query("SELECT i.information_id FROM `{$p}information` i JOIN `{$p}information_to_store` i2s ON (i2s.information_id = i.information_id AND i2s.store_id = '" . $store . "') WHERE i.status = '1'")->rows as $r) {
						$body[] = $loc($this->url->link('information/information', 'information_id=' . (int)$r['information_id']));
					}
				} elseif ($part === 'cars') {
					foreach ($this->carMakesData() as $mk) {
						$body[] = $loc($this->url->link('extension/module/vm_theme/car', 'make_id=' . (int)$mk['id']));

						foreach ($this->carModelsData($mk['id']) as $md) {
							if (!empty($md['count'])) {
								$body[] = $loc($this->url->link('extension/module/vm_theme/car', 'make_id=' . (int)$mk['id'] . '&model_id=' . (int)$md['id']));
							}
						}
					}
				} elseif (preg_match('/^p(\d+)$/', $part, $m) && (int)$m[1] > 0) {
					foreach ($this->db->query("SELECT p.product_id, p.date_modified FROM `{$p}product` p WHERE " . $active . " ORDER BY p.product_id LIMIT " . (((int)$m[1] - 1) * $per) . ", " . $per)->rows as $r) {
						$mod = substr((string)$r['date_modified'], 0, 10);
						$body[] = '<url><loc>' . htmlspecialchars(str_replace('&amp;', '&', $this->url->link('product/product', 'product_id=' . (int)$r['product_id'])), ENT_XML1, 'UTF-8') . '</loc>' . ($mod > '2000-01-01' ? '<lastmod>' . $mod . '</lastmod>' : '') . '</url>';
					}
				}

				$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode('', $body) . '</urlset>';
			}

			$this->vmCacheSet($ck, $xml);
		}

		$this->response->addHeader('Content-Type: application/xml; charset=utf-8');
		$this->response->addHeader('X-Robots-Tag: noindex');
		$this->response->setOutput($xml);
	}

	// pages Google should not index (but may follow): search results, filter combinations, sorting, cart, account
	private function noindex() {
		$route = isset($this->request->get['route']) ? (string)$this->request->get['route'] : '';
		$g = $this->request->get;

		if (preg_match('#^(product/search|product/compare|checkout/|account/|extension/module/vm_theme/catalog|information/contact|affiliate/)#', $route)) {
			return true;
		}

		foreach (array('sort', 'order', 'limit', 'filter', 'mf', 'st', 'pmin', 'pmax', 'a', 'car', 'year', 'gen', 'eng', 'cat') as $k) {
			if (isset($g[$k]) && $g[$k] !== '') {
				return true;
			}
		}

		return false;
	}

	// event: catalog/model/catalog/product/getProduct/after — a live meta description on the product page
	// (price, stock) instead of the one-size text from the import, so Google shows something worth clicking
	public function productMeta(&$route, &$args, &$output) {
		if (!is_array($output) || empty($output['product_id']) || !$this->active()
			|| !isset($this->request->get['route'], $this->request->get['product_id']) || $this->request->get['route'] !== 'product/product'
			|| (int)$this->request->get['product_id'] !== (int)$output['product_id']) {
			return;
		}

		if (!empty($output['image']) && is_file(DIR_IMAGE . $output['image'])) {
			self::$ogImage = ($this->isSecure() ? HTTPS_SERVER : HTTP_SERVER) . 'image/' . self::urlPath($output['image']);
		}

		$meta = trim(html_entity_decode((string)$output['meta_description'], ENT_QUOTES, 'UTF-8'));

		if ($meta !== '' && !preg_match('/(ціна, наявність, доставка по Україні|підбір за авто, наявність і доставка по Україні)\.?$/u', $meta)) {
			return; // written by hand: keep
		}

		$t = $this->texts();
		$unit = (float)$output['special'] ? (float)$output['special'] : (float)$output['price'];
		$price = $this->currency->format($this->tax->calculate($unit, $output['tax_class_id'], $this->config->get('config_tax')), $this->config->get('config_currency'), '', false);
		$name = html_entity_decode($output['name'], ENT_QUOTES, 'UTF-8');
		$text = sprintf($t['text_meta_product'], $name, number_format((float)$price, 0, '.', ' '), (int)$output['quantity'] > 0 ? $t['text_meta_in'] : $t['text_meta_order']);
		$output['meta_description'] = htmlspecialchars(mb_substr($text, 0, 300, 'UTF-8'), ENT_QUOTES, 'UTF-8');
	}
}
