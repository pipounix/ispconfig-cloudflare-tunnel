<?php

/*
  Helper functions for the ISPConfig Cloudflare Tunnel module
*/

//* Load the tunnel configuration from the database
function cf_tunnel_config_load() {
	global $app;
	$row = $app->db->queryOneRecord('SELECT * FROM cloudflare_tunnel_config WHERE id = 1');
	if(!$row) {
		return array(
			'api_token' => '',
			'account_id' => '',
			'tunnel_name' => '',
			'tunnel_id' => '',
			'tunnel_token' => '',
			'service_target' => 'http://localhost:80'
		);
	}
	return $row;
}

//* Save the tunnel configuration
function cf_tunnel_config_save($values) {
	global $app;
	$sql = "REPLACE INTO cloudflare_tunnel_config
		(id, api_token, account_id, tunnel_name, tunnel_id, tunnel_token, service_target, updated_at)
		VALUES (1, ?, ?, ?, ?, ?, ?, ?)";
	$app->db->query($sql,
		$values['api_token'],
		$values['account_id'],
		$values['tunnel_name'],
		$values['tunnel_id'],
		$values['tunnel_token'],
		$values['service_target'],
		date('Y-m-d H:i:s')
	);
}

//* Build a configured API client
function cf_api_factory() {
	global $app;
	$app->uses('cloudflare_tunnel_api');
	$config = cf_tunnel_config_load();
	$api = $app->cloudflare_tunnel_api;
	$api->set_config($config);
	return $api;
}

//* Access filter (admin sees all, others only their own records)
function cf_where_clause($table) {
	if($_SESSION["s"]["user"]["typ"] == 'admin') {
		return " WHERE 1=1 ";
	}
	$sys_groupid = intval($_SESSION["s"]["user"]["default_group"]);
	$sys_userid = intval($_SESSION["s"]["user"]["userid"]);
	return " WHERE ($table.sys_groupid = $sys_groupid OR $table.sys_userid = $sys_userid) ";
}

//* Load one managed domain, checking permissions
function cf_domain_get($id) {
	global $app;
	$id = intval($id);
	if($_SESSION["s"]["user"]["typ"] == 'admin') {
		return $app->db->queryOneRecord('SELECT * FROM cloudflare_domain WHERE id = ?', $id);
	}
	$sys_groupid = intval($_SESSION["s"]["user"]["default_group"]);
	$sys_userid = intval($_SESSION["s"]["user"]["userid"]);
	return $app->db->queryOneRecord('SELECT * FROM cloudflare_domain WHERE id = ? AND (sys_groupid = ? OR sys_userid = ?)', $id, $sys_groupid, $sys_userid);
}

//* List hostnames of a managed domain
function cf_hostname_list($domain_id) {
	global $app;
	return $app->db->queryAllRecords('SELECT * FROM cloudflare_domain_hostname WHERE domain_id = ? ORDER BY is_main DESC, hostname', $domain_id);
}

//* Fetch fresh zone state (status + name servers) from Cloudflare
function cf_refresh_zone_state($api, $zone) {
	$fresh = $api->get_zone($zone['zone_id']);
	if(!$fresh) return $zone;
	$zone['status'] = (isset($fresh['status'])) ? $fresh['status'] : $zone['status'];
	if(isset($fresh['name_servers']) && is_array($fresh['name_servers'])) {
		$zone['name_servers'] = implode("\n", $fresh['name_servers']);
	}
	return $zone;
}

//* Save zone state back to database
function cf_save_zone_state($domain_id, $zone) {
	global $app;
	$app->db->query('UPDATE cloudflare_domain SET status = ?, name_servers = ? WHERE id = ?',
		$zone['status'], $zone['name_servers'], $domain_id);
}

//* Create the managed domain record (zone must already be resolved/created)
function cf_domain_insert($values) {
	global $app;
	$app->db->query('INSERT INTO cloudflare_domain
		(sys_userid, sys_groupid, sys_perm_user, sys_perm_group, sys_perm_other,
		 server_id, zone, zone_id, status, name_servers, main_hostname, main_active, active, added_date)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
		$_SESSION["s"]["user"]["userid"],
		$_SESSION["s"]["user"]["default_group"],
		'riud', 'riud', '',
		1,
		$values['zone'],
		$values['zone_id'],
		$values['status'],
		$values['name_servers'],
		$values['main_hostname'],
		$values['main_active'],
		$values['active'],
		date('Y-m-d H:i:s')
	);
	return $app->db->insert_id();
}

//* Update the managed domain record (partial update, merges with existing values)
function cf_domain_update($id, $values) {
	global $app;
	$existing = cf_domain_get($id);
	if(!$existing) return false;
	$values = array_merge($existing, $values);
	$app->db->query('UPDATE cloudflare_domain SET zone = ?, zone_id = ?, status = ?, name_servers = ?,
		main_hostname = ?, main_active = ?, main_dns_record_id = ?, active = ? WHERE id = ?',
		$values['zone'], $values['zone_id'], $values['status'], $values['name_servers'],
		$values['main_hostname'], $values['main_active'], $values['main_dns_record_id'], $values['active'], $id);
	return true;
}

//* Get a single hostname record
function cf_hostname_get($id) {
	global $app;
	return $app->db->queryOneRecord('SELECT * FROM cloudflare_domain_hostname WHERE id = ?', $id);
}

//* Find a hostname record by hostname in a domain
function cf_hostname_find_by_hostname($domain_id, $hostname) {
	global $app;
	return $app->db->queryOneRecord('SELECT * FROM cloudflare_domain_hostname WHERE domain_id = ? AND hostname = ?', $domain_id, $hostname);
}

//* Update a hostname record (partial update)
function cf_hostname_update($id, $values) {
	global $app;
	$existing = cf_hostname_get($id);
	if(!$existing) return false;
	$values = array_merge($existing, $values);
	$app->db->query('UPDATE cloudflare_domain_hostname SET hostname = ?, is_main = ?, dns_record_id = ?, active = ? WHERE id = ?',
		$values['hostname'], $values['is_main'], $values['dns_record_id'], $values['active'], $id);
	return true;
}

//* Delete all hostname records of a domain
function cf_hostname_delete_by_domain($domain_id) {
	global $app;
	$app->db->query('DELETE FROM cloudflare_domain_hostname WHERE domain_id = ?', $domain_id);
}

//* Add a hostname record for a managed domain
function cf_hostname_insert($values) {
	global $app;
	$app->db->query('INSERT INTO cloudflare_domain_hostname
		(sys_userid, sys_groupid, sys_perm_user, sys_perm_group, sys_perm_other,
		 domain_id, hostname, is_main, dns_record_id, active, added_date)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
		$_SESSION["s"]["user"]["userid"],
		$_SESSION["s"]["user"]["default_group"],
		'riud', 'riud', '',
		$values['domain_id'], $values['hostname'], $values['is_main'], $values['dns_record_id'], $values['active'], date('Y-m-d H:i:s')
	);
	return $app->db->insert_id();
}

//* Delete a hostname record
function cf_hostname_delete($id) {
	global $app;
	$app->db->query('DELETE FROM cloudflare_domain_hostname WHERE id = ?', $id);
}

//* Delete a managed domain and its hostnames
function cf_domain_delete($id) {
	global $app;
	$app->db->query('DELETE FROM cloudflare_domain_hostname WHERE domain_id = ?', $id);
	$app->db->query('DELETE FROM cloudflare_domain WHERE id = ?', $id);
}

//* Does a vhost exist in ISPConfig for this hostname?
function cf_ispconfig_vhost_exists($hostname) {
	global $app;
	$hostname = strtolower(trim($hostname));
	//* Split into subdomain + domain (ISPConfig stores them separately)
	$pos = strpos($hostname, '.');
	$subdomain = '';
	$domain = $hostname;
	if($pos !== false) {
		$subdomain = substr($hostname, 0, $pos);
		$domain = substr($hostname, $pos + 1);
	}
	$rec = $app->db->queryOneRecord('SELECT domain_id FROM web_domain WHERE domain = ? AND subdomain = ? AND active = ?', $domain, $subdomain, 'y');
	if($rec === false && $pos === false) {
		$rec = $app->db->queryOneRecord('SELECT domain_id FROM web_domain WHERE domain = ? AND subdomain = ? AND active = ?', $hostname, '', 'y');
	}
	return ($rec !== false);
}

//* All managed hostnames across all managed domains (for full resync)
function cf_all_managed_hostnames() {
	global $app;
	$rows = $app->db->queryAllRecords('SELECT h.hostname, h.dns_record_id, h.is_main, d.zone_id, d.main_hostname, d.main_active
		FROM cloudflare_domain_hostname h INNER JOIN cloudflare_domain d ON h.domain_id = d.id
		WHERE h.active = ? AND d.active = ?', 'y', 'y');
	$result = array();
	if(is_array($rows)) {
		foreach($rows as $r) {
			$result[] = array(
				'hostname' => $r['hostname'],
				'dns_record_id' => $r['dns_record_id'],
				'zone_id' => $r['zone_id']
			);
		}
	}
	return $result;
}
