<?php
class ControllerExtensionModuleVmTheme extends Controller {
	// where release manifests are published (can be changed in the module settings)
	const DEFAULT_UPDATE_URL = 'https://raw.githubusercontent.com/Vaduim1919/vm-parts-theme/main/latest.json';

	private $error = array();
	private $route = 'extension/module/vm_theme';

	private function link($action = '') {
		return $this->url->link($this->route . ($action ? '/' . $action : ''), 'user_token=' . $this->session->data['user_token'], true);
	}

	private function currentDirectory() {
		return ($this->config->get('config_theme') == 'default') ? $this->config->get('theme_default_directory') : $this->config->get('config_theme');
	}

	public function index() {
		$this->load->language($this->route);
		$this->load->model('setting/setting');
		$this->load->model($this->route);

		$this->migrate();

		$this->document->setTitle($this->language->get('heading_title'));

		if ($this->request->server['REQUEST_METHOD'] == 'POST' && $this->validate()) {
			$post = $this->request->post;
			// keep values the form does not send
			foreach (array('module_vm_theme_prev_theme', 'module_vm_theme_prev_directory', 'module_vm_theme_moved', 'module_vm_theme_installed_version') as $key) {
				$post[$key] = (string)$this->config->get($key);
			}

			// the Telegram bot token is never shown back: an empty field keeps the saved one, "-" clears it
			$tok = isset($post['module_vm_theme_tg_token']) ? trim((string)$post['module_vm_theme_tg_token']) : '';
			$post['module_vm_theme_tg_token'] = $tok === '-' ? '' : ($tok !== '' ? $tok : (string)$this->config->get('module_vm_theme_tg_token'));

			// keep only real text edits (empty or unchanged = theme default)
			if (isset($post['module_vm_theme_texts']) && is_array($post['module_vm_theme_texts'])) {
				$clean = array();

				foreach ($post['module_vm_theme_texts'] as $code => $rows) {
					$defaults = $this->themeTexts($code);

					foreach ((array)$rows as $k => $v) {
						$v = trim((string)$v);

						if ($v !== '' && isset($defaults[$k]) && html_entity_decode($v, ENT_QUOTES, 'UTF-8') !== $defaults[$k]) {
							$clean[$code][$k] = $v;
						}
					}
				}

				$post['module_vm_theme_texts'] = $clean;
			}

			$this->model_setting_setting->editSetting('module_vm_theme', $post);
			$this->session->data['success'] = $this->language->get('text_success');
			$this->response->redirect($this->link());
		}

		$data['error_warning'] = isset($this->error['warning']) ? $this->error['warning'] : '';

		if (isset($this->session->data['vm_theme_error'])) {
			$data['error_warning'] = $this->session->data['vm_theme_error'];
			unset($this->session->data['vm_theme_error']);
		}

		$data['success'] = '';

		if (isset($this->session->data['success'])) {
			$data['success'] = $this->session->data['success'];
			unset($this->session->data['success']);
		}

		$data['breadcrumbs'] = array(
			array('text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'], true)),
			array('text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module', true)),
			array('text' => $this->language->get('heading_title'), 'href' => $this->link())
		);

		$data['action'] = $this->link();
		$data['activate'] = $this->link('activate');
		$data['restore'] = $this->link('restore');
		$data['cancel'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module', true);

		$fields = array(
			'module_vm_theme_status'    => 1,
			'module_vm_theme_phone2'    => '',
			'module_vm_theme_viber'     => '',
			'module_vm_theme_telegram'  => '',
			'module_vm_theme_instagram' => '',
			'module_vm_theme_facebook'  => '',
			'module_vm_theme_hours'     => '',
			'module_vm_theme_schedule'  => array(),
			'module_vm_theme_benefits'  => '',
			'module_vm_theme_hero'      => array(),
			'module_vm_theme_blocks'    => array(),
			'module_vm_theme_promos'    => array(),
			'module_vm_theme_texts'     => array(),
			'module_vm_theme_seo_text'  => array(),
			'module_vm_theme_hero_off'  => '',
			'module_vm_theme_new_days'  => 30,
			'module_vm_theme_fallback'  => '',
			'module_vm_theme_head_code' => '',
			'module_vm_theme_body_code' => '',
			'module_vm_theme_update_url' => '',
			'module_vm_theme_tg_chat'   => '',
			'module_vm_theme_lead_mail_off' => ''
		);

		foreach ($fields as $key => $default) {
			if (isset($this->request->post[$key])) {
				$data[$key] = $this->request->post[$key];
			} elseif ($this->config->has($key)) {
				$data[$key] = $this->config->get($key);
			} else {
				$data[$key] = $default;
			}
		}

		$data['seo'] = $this->seoStatus();
		$data['seo_fill_url'] = str_replace('&amp;', '&', $this->link('seoFill'));
		$data['seo_robots_url'] = str_replace('&amp;', '&', $this->link('seoRobots'));
		$data['seo_rewrite_url'] = str_replace('&amp;', '&', $this->link('seoRewrite'));
		$data['seo_settings_url'] = str_replace('&amp;', '&', $this->url->link('setting/setting', 'user_token=' . $this->session->data['user_token'], true));

		$data['tg_token_set'] = (string)$this->config->get('module_vm_theme_tg_token') !== '';
		$data['leads'] = array();
		$data['leads_new'] = 0;
		$data['lead_done_url'] = str_replace('&amp;', '&', $this->link('leadDone'));
		$data['order_url'] = str_replace('&amp;', '&', $this->url->link('sale/order/info', 'user_token=' . $this->session->data['user_token'], true));

		if ($this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX) . "vm\\_lead'")->num_rows) {
			$data['leads'] = $this->db->query("SELECT * FROM `" . DB_PREFIX . "vm_lead` ORDER BY lead_id DESC LIMIT 100")->rows;
			$data['leads_new'] = (int)$this->db->query("SELECT COUNT(*) AS n FROM `" . DB_PREFIX . "vm_lead` WHERE done = '0'")->row['n'];
		}

		$sched = is_array($data['module_vm_theme_schedule']) ? $data['module_vm_theme_schedule'] : array();
		$data['schedule_rows'] = array();

		for ($d = 0; $d < 7; $d++) {
			$r = isset($sched[$d]) && is_array($sched[$d]) ? $sched[$d] : array();
			$data['schedule_rows'][] = array('d' => $d, 'name' => $this->language->get('text_day_' . $d), 'from' => isset($r['from']) ? $r['from'] : '', 'to' => isset($r['to']) ? $r['to'] : '', 'off' => !empty($r['off']));
		}

		// hero slides: three fixed slots with the OpenCart image manager
		$this->load->model('tool/image');
		$data['placeholder'] = $this->model_tool_image->resize('no_image.png', 100, 100);
		$hero = is_array($data['module_vm_theme_hero']) ? array_values($data['module_vm_theme_hero']) : array();
		$data['hero_slides'] = array();

		for ($i = 0; $i < 3; $i++) {
			$s = isset($hero[$i]) && is_array($hero[$i]) ? $hero[$i] : array();
			$s += array('badge' => '', 'title' => '', 'text' => '', 'button' => '', 'link' => '', 'price' => '', 'image' => '');
			$s['thumb'] = ($s['image'] && is_file(DIR_IMAGE . $s['image'])) ? $this->model_tool_image->resize($s['image'], 100, 100) : $data['placeholder'];
			$data['hero_slides'][] = $s;
		}

		// home blocks
		$bdef = array(
			'top' => array('hero' => 1, 'modules' => 2, 'carbar' => 3, 'benefits' => 4),
			'low' => array('hits' => 1, 'modules' => 2, 'promos' => 3, 'wall' => 4, 'makes' => 5, 'seo' => 6)
		);
		$blim = array('hits' => 10, 'wall' => 12, 'makes' => 18);
		$bcfg = is_array($data['module_vm_theme_blocks']) ? $data['module_vm_theme_blocks'] : array();
		$data['block_rows'] = array();

		foreach ($bdef as $zone => $list) {
			foreach ($list as $key => $sort) {
				$c = isset($bcfg[$zone][$key]) && is_array($bcfg[$zone][$key]) ? $bcfg[$zone][$key] : null;
				$data['block_rows'][$zone][] = array(
					'key'   => $key,
					'name'  => $this->language->get('text_blk_' . $zone . '_' . $key),
					'help'  => $this->language->get('help_blk_' . $zone . '_' . $key),
					'on'    => $c === null ? true : !empty($c['on']),
					'sort'  => ($c !== null && isset($c['sort']) && $c['sort'] !== '') ? (int)$c['sort'] : $sort,
					'limit' => ($zone === 'low' && isset($blim[$key])) ? (($c !== null && !empty($c['limit'])) ? (int)$c['limit'] : $blim[$key]) : null
				);
			}

			usort($data['block_rows'][$zone], function ($a, $b) {
				return $a['sort'] - $b['sort'];
			});
		}

		// manual promo tiles
		$promos = is_array($data['module_vm_theme_promos']) ? array_values($data['module_vm_theme_promos']) : array();
		$data['promo_rows'] = array();

		for ($i = 0; $i < 3; $i++) {
			$r = isset($promos[$i]) && is_array($promos[$i]) ? $promos[$i] : array();
			$r += array('title' => '', 'text' => '', 'link' => '', 'image' => '');
			$r['thumb'] = ($r['image'] && is_file(DIR_IMAGE . $r['image'])) ? $this->model_tool_image->resize($r['image'], 100, 100) : $data['placeholder'];
			$data['promo_rows'][] = $r;
		}

		// texts of the storefront, per language
		$this->load->model('localisation/language');
		$over = is_array($data['module_vm_theme_texts']) ? $data['module_vm_theme_texts'] : array();
		$seo = is_array($data['module_vm_theme_seo_text']) ? $data['module_vm_theme_seo_text'] : array();
		$groups = $this->textGroups();
		$data['text_langs'] = array();

		foreach ($this->model_localisation_language->getLanguages() as $lang) {
			$defaults = $this->themeTexts($lang['code']);

			if (!$defaults) {
				continue;
			}

			$sections = array();

			foreach ($defaults as $k => $v) {
				$g = 'other';

				foreach ($groups as $gk => $prefixes) {
					foreach ($prefixes as $pre) {
						if (strpos($k, $pre) === 0) {
							$g = $gk;
							break 2;
						}
					}
				}

				$sections[$g][] = array('key' => $k, 'default' => $v, 'value' => isset($over[$lang['code']][$k]) ? $over[$lang['code']][$k] : '', 'long' => mb_strlen($v) > 70);
			}

			$ordered = array();

			foreach (array_merge(array_keys($groups), array('other')) as $gk) {
				if (!empty($sections[$gk])) {
					$ordered[] = array('title' => $this->language->get('text_tg_' . $gk), 'rows' => $sections[$gk]);
				}
			}

			$data['text_langs'][] = array('code' => $lang['code'], 'name' => $lang['name'], 'sections' => $ordered, 'edited' => isset($over[$lang['code']]) ? count($over[$lang['code']]) : 0, 'seo' => isset($seo[$lang['code']]) ? $seo[$lang['code']] : '');
		}

		$data['version'] = $this->model_extension_module_vm_theme->getVersion();
		$data['backups'] = $this->model_extension_module_vm_theme->getBackups();
		// relative URLs: work whatever HTTP(S)_SERVER says in admin/config.php (avoids blocked mixed-content requests)
		$data['check_url'] = 'index.php?route=' . $this->route . '/checkUpdate&user_token=' . $this->session->data['user_token'];

		$data['update_url'] = 'index.php?route=' . $this->route . '/update&user_token=' . $this->session->data['user_token'];
		$data['upload_action'] = $this->link('upload');
		$data['rollback'] = $this->link('rollback');
		$data['zip_ok'] = class_exists('ZipArchive');

		$data['current_directory'] = $this->currentDirectory();
		$data['is_active'] = ($data['current_directory'] == 'vm_parts');
		$data['prev_directory'] = (string)$this->config->get('module_vm_theme_prev_directory');

		$data['directories'] = array();

		foreach (glob(DIR_CATALOG . 'view/theme/*', GLOB_ONLYDIR) as $dir) {
			if (basename($dir) != 'vm_parts') {
				$data['directories'][] = basename($dir);
			}
		}

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view($this->route, $data));
	}

	// Switch the store to the vm_parts directory, remembering what was there before
	// ---------- SEO tab: friendly URLs, sitemap, robots.txt ----------

	private function seoRoot() {
		return rtrim(dirname(DIR_APPLICATION), '/\\') . '/';
	}

	private function seoHasRewrite() {
		$f = $this->seoRoot() . '.htaccess';

		return is_file($f) && preg_match('/^\s*RewriteRule\s+\^\(\[\^\?\]\*\)\s+index\.php\?_route_=/mi', (string)file_get_contents($f));
	}

	private function seoSitemapUrl() {
		$base = defined('HTTPS_CATALOG') && HTTPS_CATALOG ? HTTPS_CATALOG : HTTP_CATALOG;

		return rtrim($base, '/') . '/index.php?route=extension/module/vm_theme/sitemap';
	}

	private function seoStatus() {
		$p = DB_PREFIX;
		$langs = (int)$this->db->query("SELECT COUNT(*) AS n FROM `{$p}language` WHERE status = '1'")->row['n'];
		$missing = array();

		foreach (array('product' => 'product', 'category' => 'category', 'manufacturer' => 'manufacturer', 'information' => 'information') as $k => $t) {
			$total = (int)$this->db->query("SELECT COUNT(*) AS n FROM `{$p}" . $t . "`")->row['n'];
			$have = (int)$this->db->query("SELECT COUNT(DISTINCT query) AS n FROM `{$p}seo_url` WHERE store_id = '0' AND query LIKE '" . $k . "\\_id=%' AND keyword <> ''")->row['n'];
			$missing[$k] = max(0, $total - $have);
		}

		$robots = $this->seoRoot() . 'robots.txt';

		return array(
			'seo_on'      => (bool)$this->config->get('config_seo_url'),
			'rewrite'     => $this->seoHasRewrite(),
			'missing'     => $missing,
			'langs'       => $langs,
			'sitemap'     => $this->seoSitemapUrl(),
			'robots_has'  => is_file($robots) && stripos((string)file_get_contents($robots), 'sitemap:') !== false,
			'robots_ok'   => is_file($robots) ? is_writable($robots) : is_writable($this->seoRoot())
		);
	}

	private static function slug($text) {
		$map = array('а'=>'a','б'=>'b','в'=>'v','г'=>'h','ґ'=>'g','д'=>'d','е'=>'e','є'=>'ie','ж'=>'zh','з'=>'z','и'=>'y','і'=>'i','ї'=>'i','й'=>'i','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f','х'=>'kh','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'shch','ь'=>'','ю'=>'iu','я'=>'ia','ы'=>'y','э'=>'e','ё'=>'e','ъ'=>'',"'"=>'','’'=>'');
		$text = strtr(mb_strtolower(html_entity_decode((string)$text, ENT_QUOTES, 'UTF-8'), 'UTF-8'), $map);

		return trim(preg_replace('/[^a-z0-9]+/', '-', $text), '-');
	}

	private function seoJson($a) {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($a, JSON_UNESCAPED_UNICODE));
	}

	// create keywords only where none exist (never changes an existing URL); 3000 per call, the page repeats
	public function seoFill() {
		$this->load->language($this->route);

		if (!$this->user->hasPermission('modify', $this->route)) {
			return $this->seoJson(array('error' => $this->language->get('error_permission')));
		}

		$p = DB_PREFIX;
		$left = 3000;
		$made = 0;
		$langs = $this->db->query("SELECT language_id FROM `{$p}language` WHERE status = '1' ORDER BY sort_order, language_id")->rows;
		$first = $langs ? (int)$langs[0]['language_id'] : (int)$this->config->get('config_language_id');
		$types = array(
			'product'      => "SELECT t.product_id AS id, pd.name, t.model AS extra FROM `{$p}product` t LEFT JOIN `{$p}product_description` pd ON (pd.product_id = t.product_id AND pd.language_id = '" . $first . "')",
			'category'     => "SELECT t.category_id AS id, cd.name, '' AS extra FROM `{$p}category` t LEFT JOIN `{$p}category_description` cd ON (cd.category_id = t.category_id AND cd.language_id = '" . $first . "')",
			'manufacturer' => "SELECT t.manufacturer_id AS id, t.name, '' AS extra FROM `{$p}manufacturer` t",
			'information'  => "SELECT t.information_id AS id, d.title AS name, '' AS extra FROM `{$p}information` t LEFT JOIN `{$p}information_description` d ON (d.information_id = t.information_id AND d.language_id = '" . $first . "')"
		);

		foreach ($types as $k => $sql) {
			if ($left <= 0) {
				break;
			}

			foreach ($langs as $li => $l) {
				$lid = (int)$l['language_id'];
				$rows = $this->db->query($sql . " WHERE t." . $k . "_id NOT IN (SELECT CAST(SUBSTRING(query, " . (strlen($k) + 5) . ") AS UNSIGNED) FROM `{$p}seo_url` WHERE store_id = '0' AND language_id = '" . $lid . "' AND query LIKE '" . $k . "\\_id=%') LIMIT " . (int)$left)->rows;

				foreach ($rows as $r) {
					$name = self::slug($r['name']);
					$extra = self::slug($r['extra']);

					if ($extra !== '' && strpos($name, $extra) === false) {
						$name .= '-' . $extra;
					}

					$base = rtrim(substr($name !== '' ? $name : $k . '-' . $r['id'], 0, 90), '-') . ($li ? '-' . $lid : '');
					$kw = $base;
					$i = 2;

					while ($this->db->query("SELECT 1 FROM `{$p}seo_url` WHERE keyword = '" . $this->db->escape($kw) . "' AND store_id = '0' LIMIT 1")->num_rows) {
						$kw = $base . '-' . ($i < 3 ? (int)$r['id'] : $i);
						$i++;
					}

					$this->db->query("INSERT INTO `{$p}seo_url` SET store_id = '0', language_id = '" . $lid . "', query = '" . $k . "_id=" . (int)$r['id'] . "', keyword = '" . $this->db->escape($kw) . "'");
					$made++;
					$left--;
				}
			}
		}

		$st = $this->seoStatus();

		return $this->seoJson(array('made' => $made, 'done' => $left > 0, 'missing' => $st['missing']));
	}

	// add "Sitemap: ..." to robots.txt (backup kept as robots.txt.vm-backup)
	public function seoRobots() {
		$this->load->language($this->route);

		if (!$this->user->hasPermission('modify', $this->route)) {
			return $this->seoJson(array('error' => $this->language->get('error_permission')));
		}

		$f = $this->seoRoot() . 'robots.txt';
		$old = is_file($f) ? (string)file_get_contents($f) : "User-agent: *\n";

		if (stripos($old, 'sitemap:') === false) {
			if (is_file($f)) {
				@copy($f, $f . '.vm-backup');
			}

			if (@file_put_contents($f, rtrim($old) . "\n\nSitemap: " . $this->seoSitemapUrl() . "\n") === false) {
				return $this->seoJson(array('error' => $this->language->get('error_seo_write')));
			}
		}

		return $this->seoJson(array('ok' => 1));
	}

	// add OpenCart's friendly-URL rewrite rules to .htaccess if they are missing (backup kept as .htaccess.vm-backup)
	public function seoRewrite() {
		$this->load->language($this->route);

		if (!$this->user->hasPermission('modify', $this->route)) {
			return $this->seoJson(array('error' => $this->language->get('error_permission')));
		}

		if (!$this->seoHasRewrite()) {
			$f = $this->seoRoot() . '.htaccess';
			$old = is_file($f) ? (string)file_get_contents($f) : '';

			if (is_file($f)) {
				@copy($f, $f . '.vm-backup');
			}

			$block = "\n# VM Parts: friendly URLs (OpenCart)\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteBase /\n"
				. "RewriteRule ^sitemap\\.xml$ index.php?route=extension/module/vm_theme/sitemap [L,QSA]\n"
				. "RewriteRule ^system/storage/(.*) index.php?route=error/not_found [L]\n"
				. "RewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\n"
				. "RewriteCond %{REQUEST_URI} !.*\\.(ico|gif|jpg|jpeg|png|webp|svg|js|css|map|woff2?)$\n"
				. "RewriteRule ^([^?]*) index.php?_route_=$1 [L,QSA]\n</IfModule>\n";

			if (@file_put_contents($f, rtrim($old) . "\n" . $block) === false) {
				return $this->seoJson(array('error' => $this->language->get('error_seo_write')));
			}
		}

		return $this->seoJson(array('ok' => 1));
	}

	// mark a lead (VIN request / 1-click order) handled or not
	public function leadDone() {
		$this->load->language($this->route);
		$out = array();

		if (!$this->user->hasPermission('modify', $this->route)) {
			$out['error'] = $this->language->get('error_permission');
		} elseif (isset($this->request->post['lead_id'])) {
			$this->db->query("UPDATE `" . DB_PREFIX . "vm_lead` SET done = '" . (empty($this->request->post['done']) ? 0 : 1) . "' WHERE lead_id = '" . (int)$this->request->post['lead_id'] . "'");
			$out['ok'] = 1;
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($out));
	}

	public function activate() {
		$this->load->language($this->route);

		if (!$this->user->hasPermission('modify', $this->route)) {
			$this->session->data['vm_theme_error'] = $this->language->get('error_permission');
			$this->response->redirect($this->link());

			return;
		}

		$this->load->model('setting/setting');

		$current = $this->currentDirectory();

		if ($current != 'vm_parts') {
			$this->model_setting_setting->editSettingValue('module_vm_theme', 'module_vm_theme_prev_theme', (string)$this->config->get('config_theme'));
			$this->model_setting_setting->editSettingValue('module_vm_theme', 'module_vm_theme_prev_directory', (string)$this->config->get('theme_default_directory'));

			if (!$this->config->get('module_vm_theme_fallback')) {
				$this->model_setting_setting->editSettingValue('module_vm_theme', 'module_vm_theme_fallback', $current);
			}
		}

		$this->arrangeHomeLayout();

		$this->model_setting_setting->editSettingValue('config', 'config_theme', 'default');
		$this->model_setting_setting->editSettingValue('theme_default', 'theme_default_directory', 'vm_parts');
		$this->model_setting_setting->editSettingValue('theme_default', 'theme_default_status', '1');
		$this->model_setting_setting->editSettingValue('module_vm_theme', 'module_vm_theme_status', '1');

		$this->clearCache();

		$this->session->data['success'] = $this->language->get('text_activated');
		$this->response->redirect($this->link());
	}

	public function restore() {
		$this->load->language($this->route);

		if (!$this->user->hasPermission('modify', $this->route)) {
			$this->session->data['vm_theme_error'] = $this->language->get('error_permission');
			$this->response->redirect($this->link());

			return;
		}

		$this->doRestore();

		$this->session->data['success'] = $this->language->get('text_restored');
		$this->response->redirect($this->link());
	}

	private function doRestore() {
		$this->load->model('setting/setting');

		$this->restoreHomeLayout();

		$prev_theme = (string)$this->config->get('module_vm_theme_prev_theme');
		$prev_dir = (string)$this->config->get('module_vm_theme_prev_directory');

		$this->model_setting_setting->editSettingValue('config', 'config_theme', $prev_theme ? $prev_theme : 'default');
		$this->model_setting_setting->editSettingValue('theme_default', 'theme_default_directory', ($prev_dir && $prev_dir != 'vm_parts') ? $prev_dir : 'default');

		$this->clearCache();
	}

	// On the home page only the slider and the car filter sit next to the catalog column;
	// product blocks go full width below. The moved rows are remembered for restore().
	private function arrangeHomeLayout() {
		$query = $this->db->query("SELECT layout_id FROM `" . DB_PREFIX . "layout_route` WHERE route = 'common/home' LIMIT 1");

		if (!$query->num_rows) {
			return;
		}

		$layout_id = (int)$query->row['layout_id'];

		$moved = json_decode((string)$this->config->get('module_vm_theme_moved'), true);

		if (!is_array($moved)) {
			$moved = array();
		}

		$rows = $this->db->query("SELECT layout_module_id, code, sort_order FROM `" . DB_PREFIX . "layout_module` WHERE layout_id = '" . $layout_id . "' AND position = 'content_top'")->rows;

		foreach ($rows as $row) {
			$code = strtok($row['code'], '.');

			if (in_array($code, array('slideshow', 'vm_carfilter', 'html', 'banner'))) {
				continue;
			}

			$this->db->query("UPDATE `" . DB_PREFIX . "layout_module` SET position = 'content_bottom', sort_order = '" . ((int)$row['sort_order'] - 100) . "' WHERE layout_module_id = '" . (int)$row['layout_module_id'] . "'");
			$moved[] = (int)$row['layout_module_id'];
		}

		$this->load->model('setting/setting');
		$this->saveValue('module_vm_theme_moved', json_encode(array_values(array_unique($moved))));
	}

	private function restoreHomeLayout() {
		$moved = json_decode((string)$this->config->get('module_vm_theme_moved'), true);

		if (is_array($moved) && $moved) {
			foreach ($moved as $id) {
				$this->db->query("UPDATE `" . DB_PREFIX . "layout_module` SET position = 'content_top', sort_order = sort_order + 100 WHERE layout_module_id = '" . (int)$id . "' AND position = 'content_bottom'");
			}
		}

		$this->saveValue('module_vm_theme_moved', '');
	}

	// default storefront texts of the theme for one language (catalog language file)
	private function themeTexts($code) {
		$code = basename((string)$code);
		$file = DIR_CATALOG . 'language/' . $code . '/extension/module/vm_theme.php';
		$en = DIR_CATALOG . 'language/en-gb/extension/module/vm_theme.php';
		$load = function ($f) {
			$_ = array();

			if (is_file($f)) {
				include $f;
			}

			return $_;
		};

		return is_file($file) ? array_merge($load($en), $load($file)) : array();
	}

	private function textGroups() {
		return array(
			'header'  => array('text_catalog', 'text_all', 'text_callback', 'text_search', 'text_find', 'text_wishlist', 'text_account', 'text_cart', 'text_menu', 'text_home', 'text_chat', 'text_sale', 'text_contacts', 'text_s_', 'text_all_cats', 'text_cart_word'),
			'home'    => array('text_hero', 'text_hits', 'text_all_short', 'text_promo', 'text_popular', 'text_by_make', 'text_need_help', 'text_write_us'),
			'card'    => array('text_buy', 'text_code', 'text_fits', 'text_in_stock', 'text_out_stock', 'text_hit', 'text_new', 'text_qty', 'text_wh_', 'text_pop_', 'text_fav_'),
			'product' => array('text_tab_', 'text_ch_', 'text_cmp_', 'text_compat', 'text_make', 'text_model_car', 'text_years', 'text_no_compat', 'text_desc_auto', 'text_oe', 'text_an_', 'text_now', 'text_all_years'),
			'car'     => array('text_car_'),
			'filter'  => array('text_f_'),
			'account' => array('text_auth_', 'text_acc_', 'ac_'),
			'footer'  => array('text_info', 'text_buyers', 'text_cabinet', 'text_social', 'text_delivery_box', 'text_payment_box', 'text_return_box', 'text_payments', 'text_footer_', 'text_sched_', 'text_day_', 'text_dshort_')
		);
	}

	private function saveValue($key, $value) {
		$this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE store_id = '0' AND `code` = 'module_vm_theme' AND `key` = '" . $this->db->escape($key) . "'");
		$this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET store_id = '0', `code` = 'module_vm_theme', `key` = '" . $this->db->escape($key) . "', `value` = '" . $this->db->escape($value) . "', serialized = '0'");
		$this->config->set($key, $value);
	}

	// Runs once after the files were updated: re-register events, add settings new versions need.
	private function migrate() {
		$this->load->model($this->route);

		$file_version = $this->model_extension_module_vm_theme->getVersion();

		if ((string)$this->config->get('module_vm_theme_installed_version') === $file_version) {
			return;
		}

		if (!$this->config->has('module_vm_theme_status')) {
			return; // not installed yet
		}

		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode('vm_theme');
		$this->model_setting_event->addEvent('vm_theme', 'catalog/view/*/before', 'extension/module/vm_theme/view', 1, 501);
		$this->model_setting_event->addEvent('vm_theme', 'catalog/controller/*/before', 'extension/module/vm_theme/secure', 1, 0);
		$this->model_setting_event->addEvent('vm_theme', 'catalog/model/catalog/product/getProducts/before', 'extension/module/vm_theme/searchProducts', 1, 0);
		$this->model_setting_event->addEvent('vm_theme', 'catalog/model/catalog/product/getTotalProducts/before', 'extension/module/vm_theme/searchTotal', 1, 0);
		$this->model_setting_event->addEvent('vm_theme', 'catalog/model/catalog/product/getProduct/after', 'extension/module/vm_theme/productMeta', 1, 0);

		if (!$this->config->has('module_vm_theme_update_url')) {
			$this->saveValue('module_vm_theme_update_url', self::DEFAULT_UPDATE_URL);
		}

		$this->saveValue('module_vm_theme_installed_version', $file_version);
		$this->clearCache();
	}

	private function json($data) {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($data));
	}

	private function errorText($code, $detail = '') {
		$text = $this->language->get('error_upd_' . $code);

		if ($text == 'error_upd_' . $code) {
			$text = $this->language->get('error_upd_generic') . ' (' . $code . ')';
		}

		return $text . ($detail ? ' — ' . $detail : '');
	}

	private function manifestUrl() {
		$url = trim(html_entity_decode((string)$this->config->get('module_vm_theme_update_url'), ENT_QUOTES, 'UTF-8'));

		return $url ? $url : self::DEFAULT_UPDATE_URL;
	}

	public function checkUpdate() {
		$this->load->language($this->route);
		$this->load->model($this->route);

		if (!$this->user->hasPermission('modify', $this->route)) {
			return $this->json(array('error' => $this->language->get('error_permission')));
		}

		$res = $this->model_extension_module_vm_theme->checkManifest($this->manifestUrl());

		if (isset($res['error'])) {
			return $this->json(array('error' => $this->errorText($res['error'], isset($res['detail']) ? $res['detail'] : '')));
		}

		$res['message'] = $res['newer'] ? sprintf($this->language->get('text_upd_available'), $res['version'], $res['current']) : sprintf($this->language->get('text_upd_latest'), $res['current']);

		return $this->json($res);
	}

	public function update() {
		$this->load->language($this->route);
		$this->load->model($this->route);

		if (!$this->user->hasPermission('modify', $this->route) || $this->request->server['REQUEST_METHOD'] != 'POST') {
			return $this->json(array('error' => $this->language->get('error_permission')));
		}

		$m = $this->model_extension_module_vm_theme->checkManifest($this->manifestUrl());

		if (isset($m['error'])) {
			return $this->json(array('error' => $this->errorText($m['error'], isset($m['detail']) ? $m['detail'] : '')));
		}

		$dl = $this->model_extension_module_vm_theme->fetch($m['zip'], ModelExtensionModuleVmTheme::MAX_ZIP);

		if (isset($dl['error'])) {
			return $this->json(array('error' => $this->errorText($dl['error'], isset($dl['detail']) ? $dl['detail'] : '')));
		}

		$tmp = tempnam(sys_get_temp_dir(), 'vmt');
		file_put_contents($tmp, $dl['body']);

		$res = $this->model_extension_module_vm_theme->installZip($tmp, $m['sha256']);
		@unlink($tmp);

		if (isset($res['error'])) {
			return $this->json(array('error' => $this->errorText($res['error'], isset($res['detail']) ? $res['detail'] : '')));
		}

		return $this->json(array('success' => sprintf($this->language->get('text_upd_done'), $res['version'], $res['files']) . ($res['skipped'] ? ' ' . sprintf($this->language->get('text_upd_skipped'), count($res['skipped'])) : '')));
	}

	public function upload() {
		$this->load->language($this->route);
		$this->load->model($this->route);

		if (!$this->user->hasPermission('modify', $this->route)) {
			$this->session->data['vm_theme_error'] = $this->language->get('error_permission');
		} elseif (empty($this->request->files['file']['tmp_name']) || !is_uploaded_file($this->request->files['file']['tmp_name'])) {
			$this->session->data['vm_theme_error'] = $this->errorText('nofile');
		} else {
			$res = $this->model_extension_module_vm_theme->installZip($this->request->files['file']['tmp_name']);

			if (isset($res['error'])) {
				$this->session->data['vm_theme_error'] = $this->errorText($res['error'], isset($res['detail']) ? $res['detail'] : '');
			} else {
				$this->session->data['success'] = sprintf($this->language->get('text_upd_done'), $res['version'], $res['files']) . ($res['skipped'] ? ' ' . sprintf($this->language->get('text_upd_skipped'), count($res['skipped'])) : '');
			}
		}

		$this->response->redirect($this->link());
	}

	public function rollback() {
		$this->load->language($this->route);
		$this->load->model($this->route);

		if (!$this->user->hasPermission('modify', $this->route)) {
			$this->session->data['vm_theme_error'] = $this->language->get('error_permission');
		} else {
			$res = $this->model_extension_module_vm_theme->rollback(isset($this->request->get['backup']) ? $this->request->get['backup'] : '');

			if (isset($res['error'])) {
				$this->session->data['vm_theme_error'] = $this->errorText($res['error']);
			} else {
				$this->session->data['success'] = sprintf($this->language->get('text_upd_rolled'), $res['version']);
			}
		}

		$this->response->redirect($this->link());
	}

	private function clearCache() {
		// twig cache of the storefront
		$files = glob(DIR_CACHE . 'template/*/*');

		if ($files) {
			foreach ($files as $file) {
				if (is_file($file)) {
					@unlink($file);
				}
			}
		}
	}

	public function install() {
		$this->load->model('setting/event');
		$this->load->model('setting/setting');
		$this->load->model($this->route);

		$this->model_setting_event->deleteEventByCode('vm_theme');
		// 501: right after the core theme event (500), before the language event (998)
		$this->model_setting_event->addEvent('vm_theme', 'catalog/view/*/before', 'extension/module/vm_theme/view', 1, 501);
		$this->model_setting_event->addEvent('vm_theme', 'catalog/controller/*/before', 'extension/module/vm_theme/secure', 1, 0);
		$this->model_setting_event->addEvent('vm_theme', 'catalog/model/catalog/product/getProducts/before', 'extension/module/vm_theme/searchProducts', 1, 0);
		$this->model_setting_event->addEvent('vm_theme', 'catalog/model/catalog/product/getTotalProducts/before', 'extension/module/vm_theme/searchTotal', 1, 0);
		$this->model_setting_event->addEvent('vm_theme', 'catalog/model/catalog/product/getProduct/after', 'extension/module/vm_theme/productMeta', 1, 0);

		$head = '';
		$seed = DIR_APPLICATION . 'controller/extension/module/vm_theme_head.txt';

		if (is_file($seed)) {
			$head = file_get_contents($seed);
		}

		$this->model_setting_setting->editSetting('module_vm_theme', array(
			'module_vm_theme_status'    => 1,
			'module_vm_theme_phone2'    => '',
			'module_vm_theme_viber'     => '',
			'module_vm_theme_telegram'  => '',
			'module_vm_theme_instagram' => 'https://www.instagram.com/v_m_auto_parts/',
			'module_vm_theme_facebook'  => 'https://www.facebook.com/p/VM-Auto-Parts-61576288277241/',
			'module_vm_theme_hours'     => '',
			'module_vm_theme_benefits'  => "Доставка по Україні | Нова Пошта, Укрпошта\nПідбір за VIN | Перевіримо сумісність\nОплата при отриманні | або карткою онлайн\nПовернення 14 днів | якщо деталь не підійшла",
			'module_vm_theme_new_days'  => 30,
			'module_vm_theme_fallback'  => $this->currentDirectory() != 'vm_parts' ? $this->currentDirectory() : '',
			'module_vm_theme_head_code' => $head,
			'module_vm_theme_body_code' => '',
			'module_vm_theme_prev_theme' => '',
			'module_vm_theme_prev_directory' => '',
			'module_vm_theme_update_url' => self::DEFAULT_UPDATE_URL,
			'module_vm_theme_installed_version' => $this->model_extension_module_vm_theme->getVersion()
		));
	}

	public function uninstall() {
		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode('vm_theme');

		// never leave the store pointing to a theme whose helper is gone
		if ($this->currentDirectory() == 'vm_parts') {
			$this->doRestore();
		}
	}

	protected function validate() {
		if (!$this->user->hasPermission('modify', $this->route)) {
			$this->error['warning'] = $this->language->get('error_permission');
		}

		return !$this->error;
	}
}
