<?php

/*
  Cloudflare Tunnel plugin for ISPConfig
  Keeps the tunnel routes in sync when websites are created or removed,
  and writes the cloudflared systemd service.
*/

class cloudflare_tunnel_plugin {

	var $plugin_name = 'cloudflare_tunnel_plugin';
	var $class_name = 'cloudflare_tunnel_plugin';

	//* This function is called during ispconfig installation to determine
	//  if a symlink shall be created for this plugin.
	function onInstall() {
		return true;
	}

	//* This function is called when the plugin is loaded
	function onLoad() {
		global $app;

		$app->plugins->registerEvent('web_domain_insert', $this->plugin_name, 'web_domain_insert');
		$app->plugins->registerEvent('web_domain_update', $this->plugin_name, 'web_domain_update');
		$app->plugins->registerEvent('web_domain_delete', $this->plugin_name, 'web_domain_delete');
		$app->plugins->registerEvent('cloudflare_tunnel_config_update', $this->plugin_name, 'config_update');
		$app->plugins->registerEvent('server_insert', $this->plugin_name, 'server_service');
		$app->plugins->registerEvent('server_update', $this->plugin_name, 'server_service');
	}

	//* Called when the Cloudflare service flag is toggled in
	//  System -> Server -> Services: start/stop the cloudflared daemon
	function server_service($event_name, $data) {
		global $app;

		$enabled = isset($data['new']['cloudflare_server']) && $data['new']['cloudflare_server'] == 1;
		if($enabled) {
			$app->log('cloudflare_tunnel: cloudflare service enabled on server, (re)starting cloudflared', LOGLEVEL_DEBUG);
			$this->update_cloudflared_service();
		} else {
			$app->log('cloudflare_tunnel: cloudflare service disabled on server, stopping cloudflared', LOGLEVEL_DEBUG);
			exec('systemctl stop cloudflared > /dev/null 2>&1');
			exec('systemctl disable cloudflared > /dev/null 2>&1');
		}
	}

	//* Load the tunnel configuration
	private function load_config() {
		global $app;
		$config = $app->db->queryOneRecord('SELECT * FROM cloudflare_tunnel_config WHERE id = 1');
		if(!$config) return array();
		return $config;
	}

	//* Load API class and apply config
	private function get_api($config) {
		global $app;
		$app->uses('cloudflare_tunnel_api');
		$api = $app->cloudflare_tunnel_api;
		$api->set_config($config);
		return $api;
	}

	//* Helper: is this hostname managed by the cloudflare module?
	private function is_managed_hostname($hostname) {
		global $app;
		$hostname = strtolower(trim($hostname));
		if($hostname == '') return false;
		//* Match managed subdomains
		$rec = $app->db->queryOneRecord('SELECT h.*, d.zone_id, d.main_hostname FROM cloudflare_domain_hostname h INNER JOIN cloudflare_domain d ON h.domain_id = d.id WHERE h.hostname = ?', $hostname);
		if($rec) return $rec;
		//* Also match wildcard entries (*.domain)
		$pos = strpos($hostname, '.');
		if($pos !== false) {
			$parent = substr($hostname, $pos + 1);
			$rec = $app->db->queryOneRecord('SELECT h.*, d.zone_id, d.main_hostname FROM cloudflare_domain_hostname h INNER JOIN cloudflare_domain d ON h.domain_id = d.id WHERE h.hostname = ?', '*.' . $parent);
			if($rec) return $rec;
		}
		//* Match the domain apex (main route)
		$rec = $app->db->queryOneRecord('SELECT d.id AS domain_id, d.zone_id, d.main_hostname, d.main_dns_record_id AS dns_record_id, d.main_active AS active FROM cloudflare_domain d WHERE d.main_hostname = ? AND d.main_active = ?', $hostname, 'y');
		if($rec) return $rec;
		return false;
	}

	//* Called on web_domain insert
	function web_domain_insert($web_domain) {
		$this->sync_web_domain($web_domain);
	}

	//* Called on web_domain update
	function web_domain_update($web_domain) {
		$this->sync_web_domain($web_domain);
	}

	//* Ensure the tunnel routes and DNS exist for the website hostname(s)
	private function sync_web_domain($web_domain) {
		global $app;

		if(!isset($web_domain['domain']) || $web_domain['domain'] == '') return;

		$hostnames = array();
		$domain = strtolower(trim($web_domain['domain']));
		$hostnames[] = $domain;
		if(isset($web_domain['subdomain']) && $web_domain['subdomain'] != '') {
			$hostnames[] = strtolower(trim($web_domain['subdomain'])) . '.' . $domain;
		}

		$config = $this->load_config();
		if(!isset($config['api_token']) || $config['api_token'] == '' || !isset($config['tunnel_id']) || $config['tunnel_id'] == '') {
			return;
		}
		$api = $this->get_api($config);

		foreach($hostnames as $hostname) {
			$managed = $this->is_managed_hostname($hostname);
			if(!$managed) continue;

			$app->log('cloudflare_tunnel: syncing hostname ' . $hostname, LOGLEVEL_DEBUG);
			$record_id = $api->ensure_hostname($hostname, $managed['zone_id'], $managed['dns_record_id']);
			if($record_id) {
				if(isset($managed['id']) && $managed['id'] > 0) {
					if($record_id != $managed['dns_record_id']) {
						$app->db->query('UPDATE cloudflare_domain_hostname SET dns_record_id = ? WHERE id = ?', $record_id, $managed['id']);
					}
					$app->db->query('UPDATE cloudflare_domain_hostname SET active = ? WHERE id = ?', 'y', $managed['id']);
				} else {
					//* Apex hostname -> update the domain record
					$app->db->query('UPDATE cloudflare_domain SET main_dns_record_id = ?, main_active = ? WHERE id = ?', $record_id, 'y', $managed['domain_id']);
				}
			} else {
				$app->log('cloudflare_tunnel: sync failed for ' . $hostname . ': ' . $api->last_error, LOGLEVEL_WARN);
			}
		}
	}

	//* Called on web_domain delete
	function web_domain_delete($web_domain) {
		global $app;

		if(!isset($web_domain['domain']) || $web_domain['domain'] == '') return;

		$config = $this->load_config();
		if(!isset($config['api_token']) || $config['api_token'] == '' || !isset($config['tunnel_id']) || $config['tunnel_id'] == '') {
			return;
		}
		$api = $this->get_api($config);

		$domain = strtolower(trim($web_domain['domain']));
		$hostnames = array($domain);
		if(isset($web_domain['subdomain']) && $web_domain['subdomain'] != '') {
			$hostnames[] = strtolower(trim($web_domain['subdomain'])) . '.' . $domain;
		}

		foreach($hostnames as $hostname) {
			$managed = $this->is_managed_hostname($hostname);
			if(!$managed) continue;
			$app->log('cloudflare_tunnel: removing hostname ' . $hostname, LOGLEVEL_DEBUG);
			$api->remove_hostname($hostname, $managed['zone_id'], $managed['dns_record_id']);
			if(isset($managed['id']) && $managed['id'] > 0) {
				$app->db->query('UPDATE cloudflare_domain_hostname SET dns_record_id = ? WHERE id = ?', '', $managed['id']);
			} else {
				$app->db->query('UPDATE cloudflare_domain SET main_dns_record_id = ?, main_active = ? WHERE id = ?', '', 'n', $managed['domain_id']);
			}
		}
	}

	//* Called when the tunnel config is saved via the panel: update the systemd service
	function config_update($data) {
		$this->update_cloudflared_service();
	}

	//* Install/update the cloudflared systemd service
	function update_cloudflared_service() {
		global $app;

		$config = $this->load_config();
		if(!isset($config['tunnel_token']) || $config['tunnel_token'] == '') {
			//* Nothing to run without a tunnel token
			return;
		}

		$app->log('cloudflare_tunnel: writing cloudflared systemd service', LOGLEVEL_DEBUG);

		//* Find the cloudflared binary
		$binary = '/usr/local/bin/cloudflared';
		if(!file_exists($binary)) {
			$binary = '/usr/bin/cloudflared';
		}
		if(!file_exists($binary)) {
			$app->log('cloudflare_tunnel: cloudflared binary not found', LOGLEVEL_ERROR);
			return;
		}

		$service = "[Unit]\n"
			. "Description=Cloudflare Tunnel\n"
			. "After=network-online.target\n"
			. "Wants=network-online.target\n"
			. "\n"
			. "[Service]\n"
			. "Type=simple\n"
			. "ExecStart=" . $binary . " tunnel run --token " . $config['tunnel_token'] . "\n"
			. "Restart=on-failure\n"
			. "RestartSec=5\n"
			. "NoNewPrivileges=yes\n"
			. "\n"
			. "[Install]\n"
			. "WantedBy=multi-user.target\n";

		@file_put_contents('/etc/systemd/system/cloudflared.service', $service);
		exec('systemctl daemon-reload > /dev/null 2>&1');
		exec('systemctl enable cloudflared > /dev/null 2>&1');
		exec('systemctl restart cloudflared > /dev/null 2>&1');
	}
}

?>
