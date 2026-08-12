<?php

/*
  Cloudflare Tunnel API client for ISPConfig
  - Manages zones, DNS records (CNAME -> tunnel) and Cloudflare Tunnel ingress.
*/

class cloudflare_tunnel_api {

	public $api_token = '';
	public $account_id = '';
	public $tunnel_id = '';
	public $tunnel_name = '';
	public $service_target = 'http://localhost:80';
	public $last_error = '';
	public $last_error_code = 0;

	private $api_base = 'https://api.cloudflare.com/client/v4';

	public function __construct($api_token = '', $account_id = '', $tunnel_id = '', $tunnel_name = '', $service_target = 'http://localhost:80') {
		$this->api_token = $api_token;
		$this->account_id = $account_id;
		$this->tunnel_id = $tunnel_id;
		$this->tunnel_name = $tunnel_name;
		$this->service_target = $service_target;
	}

	public function set_config($config) {
		if(isset($config['api_token'])) $this->api_token = $config['api_token'];
		if(isset($config['account_id'])) $this->account_id = $config['account_id'];
		if(isset($config['tunnel_id'])) $this->tunnel_id = $config['tunnel_id'];
		if(isset($config['tunnel_name'])) $this->tunnel_name = $config['tunnel_name'];
		if(isset($config['service_target']) && $config['service_target'] != '') $this->service_target = $config['service_target'];
	}

	public function is_configured() {
		return ($this->api_token != '');
	}

	//* Generic API request
	public function request($method, $path, $body = null) {
		$this->last_error = '';
		$this->last_error_code = 0;
		if($this->api_token == '') {
			$this->last_error = 'No API token configured.';
			return false;
		}
		$url = $this->api_base . $path;
		$ch = curl_init($url);
		$options = array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_HTTPHEADER => array(
				'Authorization: Bearer ' . $this->api_token,
				'Content-Type: application/json'
			)
		);
		curl_setopt_array($ch, $options);
		if($method == 'POST') {
			curl_setopt($ch, CURLOPT_POST, true);
		} elseif($method == 'PUT') {
			curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
		} elseif($method == 'DELETE') {
			curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
		}
		if($body !== null && is_array($body)) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
		}
		$response = curl_exec($ch);
		$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if(curl_errno($ch)) {
			$this->last_error = 'cURL error: ' . curl_error($ch);
			curl_close($ch);
			return false;
		}
		curl_close($ch);

		$data = json_decode($response, true);
		if(!is_array($data)) {
			$this->last_error = 'Invalid response from Cloudflare API (HTTP ' . $http_code . ').';
			return false;
		}
		if(isset($data['success']) && $data['success'] == true) {
			return $data;
		}
		//* Error handling
		$this->last_error_code = $http_code;
		if(isset($data['errors']) && is_array($data['errors'])) {
			$msgs = array();
			foreach($data['errors'] as $err) {
				$msgs[] = (isset($err['message']) ? $err['message'] : 'Unknown error');
			}
			$this->last_error = implode('; ', $msgs);
		} elseif(isset($data['messages']) && is_array($data['messages'])) {
			$msgs = array();
			foreach($data['messages'] as $m) {
				$msgs[] = (isset($m['message']) ? $m['message'] : '');
			}
			$this->last_error = implode('; ', $msgs);
		} else {
			$this->last_error = 'Unknown Cloudflare API error (HTTP ' . $http_code . ').';
		}
		return false;
	}

	//* Verify token and detect account
	public function get_account_id() {
		if($this->account_id != '') return $this->account_id;
		$data = $this->request('GET', '/accounts?per_page=50');
		if(!$data) return false;
		$result = $data['result'];
		if(empty($result)) {
			$this->last_error = 'No Cloudflare account found for this token.';
			return false;
		}
		//* Prefer the first account
		$this->account_id = $result[0]['id'];
		return $this->account_id;
	}

	//* Find a tunnel by name
	public function find_tunnel_by_name($name = '') {
		if($name == '') $name = $this->tunnel_name;
		$account_id = $this->get_account_id();
		if(!$account_id) return false;
		$data = $this->request('GET', '/accounts/' . $account_id . '/cfd_tunnel?name=' . urlencode($name));
		if(!$data) return false;
		$result = $data['result'];
		if(empty($result)) return false;
		$this->tunnel_id = $result[0]['id'];
		if($this->tunnel_name == '') $this->tunnel_name = $name;
		return $this->tunnel_id;
	}

	//* Get tunnel info by id (returns secret when available)
	public function get_tunnel($tunnel_id = '') {
		if($tunnel_id == '') $tunnel_id = $this->tunnel_id;
		$account_id = $this->get_account_id();
		if(!$account_id || $tunnel_id == '') return false;
		$data = $this->request('GET', '/accounts/' . $account_id . '/cfd_tunnel/' . $tunnel_id);
		if(!$data) return false;
		return $data['result'];
	}

	//* Create a tunnel (remotely managed, ingress is configured via API)
	public function create_tunnel($name = '') {
		if($name == '') $name = $this->tunnel_name;
		$account_id = $this->get_account_id();
		if(!$account_id) return false;
		if($name == '') {
			$this->last_error = 'No tunnel name given.';
			return false;
		}
		$data = $this->request('POST', '/accounts/' . $account_id . '/cfd_tunnel', array(
			'name' => $name,
			'config_src' => 'cloudflare'
		));
		if(!$data) return false;
		$this->tunnel_id = $data['result']['id'];
		$this->tunnel_name = $data['result']['name'];
		return $this->tunnel_id;
	}

	//* Get the installation token (JWT) for a tunnel
	public function get_tunnel_token($tunnel_id = '') {
		if($tunnel_id == '') $tunnel_id = $this->tunnel_id;
		$account_id = $this->get_account_id();
		if(!$account_id || $tunnel_id == '') return false;
		$data = $this->request('GET', '/accounts/' . $account_id . '/cfd_tunnel/' . $tunnel_id . '/token');
		if(!$data) return false;
		return $data['result'];
	}

	//* Decode a cloudflared installation token (JWT) into credentials
	public function decode_tunnel_token($token) {
		$parts = explode('.', $token);
		if(count($parts) < 2) {
			$this->last_error = 'Invalid tunnel token.';
			return false;
		}
		$payload = json_decode($this->base64url_decode($parts[1]), true);
		if(!is_array($payload)) {
			$this->last_error = 'Could not decode tunnel token payload.';
			return false;
		}
		$credentials = array(
			'AccountTag' => (isset($payload['a'])) ? $payload['a'] : '',
			'TunnelID' => (isset($payload['t'])) ? $payload['t'] : '',
			'TunnelSecret' => (isset($payload['s'])) ? $payload['s'] : ''
		);
		if($credentials['TunnelSecret'] == '') {
			$this->last_error = 'Tunnel token does not contain a secret.';
			return false;
		}
		if($credentials['AccountTag'] != '' && $this->account_id == '') $this->account_id = $credentials['AccountTag'];
		if($credentials['TunnelID'] != '' && $this->tunnel_id == '') $this->tunnel_id = $credentials['TunnelID'];
		return $credentials;
	}

	//* Tunnel hostname used for DNS CNAME records
	public function get_tunnel_hostname() {
		if($this->tunnel_id == '') return false;
		return $this->tunnel_id . '.cfargotunnel.com';
	}

	//* Find a zone by name
	public function find_zone($domain) {
		$data = $this->request('GET', '/zones?name=' . urlencode($domain));
		if(!$data) return false;
		$result = $data['result'];
		if(empty($result)) return false;
		return $result[0];
	}

	//* Create a zone (adds domain to Cloudflare account)
	public function create_zone($domain) {
		$data = $this->request('POST', '/zones', array(
			'name' => $domain,
			'jump_start' => false
		));
		if(!$data) return false;
		return $data['result'];
	}

	//* Get zone info
	public function get_zone($zone_id) {
		$data = $this->request('GET', '/zones/' . $zone_id);
		if(!$data) return false;
		return $data['result'];
	}

	//* List DNS records, optionally filtered
	public function list_dns_records($zone_id, $name = '', $type = '', $content = '') {
		$records = array();
		$page = 1;
		$total_pages = 1;
		do {
			$params = '?per_page=100&page=' . $page;
			if($name != '') $params .= '&name=' . urlencode($name);
			if($type != '') $params .= '&type=' . urlencode($type);
			if($content != '') $params .= '&content=' . urlencode($content);
			$data = $this->request('GET', '/zones/' . $zone_id . '/dns_records' . $params);
			if(!$data) return false;
			if(!empty($data['result'])) $records = array_merge($records, $data['result']);
			if(isset($data['result_info']['total_pages'])) {
				$total_pages = $data['result_info']['total_pages'];
			}
			$page++;
		} while($page <= $total_pages);
		return $records;
	}

	//* Create a DNS record
	public function create_dns_record($zone_id, $name, $content, $type = 'CNAME', $proxied = true) {
		$data = $this->request('POST', '/zones/' . $zone_id . '/dns_records', array(
			'type' => $type,
			'name' => $name,
			'content' => $content,
			'proxied' => $proxied,
			'ttl' => 1
		));
		if(!$data) return false;
		return $data['result'];
	}

	//* Delete a DNS record
	public function delete_dns_record($zone_id, $record_id) {
		$data = $this->request('DELETE', '/zones/' . $zone_id . '/dns_records/' . $record_id);
		if(!$data) return false;
		return true;
	}

	//* Get tunnel ingress configuration
	public function get_tunnel_config($tunnel_id = '') {
		if($tunnel_id == '') $tunnel_id = $this->tunnel_id;
		$account_id = $this->get_account_id();
		if(!$account_id || $tunnel_id == '') return false;
		$data = $this->request('GET', '/accounts/' . $account_id . '/cfd_tunnel/' . $tunnel_id . '/configurations');
		if(!$data) return false;
		return $data['result'];
	}

	//* Set tunnel ingress configuration
	public function put_tunnel_config($tunnel_id, $ingress, $warp_routing = null) {
		$account_id = $this->get_account_id();
		if(!$account_id || $tunnel_id == '') return false;
		$config = array('config' => array('ingress' => $ingress));
		if($warp_routing !== null) {
			$config['config']['warp_routing'] = $warp_routing;
		}
		$data = $this->request('PUT', '/accounts/' . $account_id . '/cfd_tunnel/' . $tunnel_id . '/configurations', $config);
		if(!$data) return false;
		return true;
	}

	//* Build the full ingress list for the managed hostnames (specific first, then wildcards, then fallback)
	public function build_ingress($hostnames) {
		$ingress = array();
		$specific = array();
		$wildcard = array();
		foreach($hostnames as $h) {
			$h = strtolower(trim($h));
			if($h == '') continue;
			if(strpos($h, '*.') === 0) {
				$wildcard[] = $h;
			} else {
				$specific[] = $h;
			}
		}
		sort($specific);
		sort($wildcard);
		foreach($specific as $h) {
			$ingress[] = array('hostname' => $h, 'service' => $this->service_target);
		}
		foreach($wildcard as $h) {
			$ingress[] = array('hostname' => $h, 'service' => $this->service_target);
		}
		$ingress[] = array('service' => 'http_status:404');
		return $ingress;
	}

	//* Ensure a hostname has DNS (CNAME -> tunnel) and ingress rule
	public function ensure_hostname($hostname, $zone_id = '', $record_id = '') {
		$hostname = strtolower(trim($hostname));
		$tunnel_hostname = $this->get_tunnel_hostname();
		if(!$tunnel_hostname) {
			$this->last_error = 'Tunnel is not configured (no tunnel id).';
			return false;
		}
		$clean = str_replace('*.', '', $hostname);

		//* Find the zone for this hostname
		if($zone_id == '') {
			$zone = $this->find_zone($clean);
			if(!$zone) {
				$this->last_error = 'Domain "' . $clean . '" is not a zone in your Cloudflare account.';
				return false;
			}
			$zone_id = $zone['id'];
		}

		//* Create DNS record if missing
		if($record_id == '') {
			$records = $this->list_dns_records($zone_id, $hostname, 'CNAME', $tunnel_hostname);
			if($records === false) return false;
			if(empty($records)) {
				$rec = $this->create_dns_record($zone_id, $hostname, $tunnel_hostname);
				if(!$rec) return false;
				$record_id = $rec['id'];
			} else {
				$record_id = $records[0]['id'];
			}
		}

		//* Ensure ingress rule exists
		$config = $this->get_tunnel_config();
		if($config === false) return false;
		$ingress = $config['config']['ingress'];
		$exists = false;
		foreach($ingress as $entry) {
			if(isset($entry['hostname']) && $entry['hostname'] == $hostname) {
				$exists = true;
				break;
			}
		}
		if(!$exists) {
			$ingress[] = array('hostname' => $hostname, 'service' => $this->service_target);
			$warp_routing = (isset($config['config']['warp_routing'])) ? $config['config']['warp_routing'] : array('enabled' => false);
			if(!$this->put_tunnel_config($this->tunnel_id, $ingress, $warp_routing)) return false;
		}

		return $record_id;
	}

	//* Remove DNS record and ingress rule for a hostname
	public function remove_hostname($hostname, $zone_id = '', $record_id = '') {
		$hostname = strtolower(trim($hostname));
		$tunnel_hostname = $this->get_tunnel_hostname();
		$clean = str_replace('*.', '', $hostname);

		if($record_id == '' || $zone_id == '') {
			if($zone_id == '') {
				$zone = $this->find_zone($clean);
				if($zone) $zone_id = $zone['id'];
			}
			if($zone_id != '') {
				$records = $this->list_dns_records($zone_id, $hostname, 'CNAME', $tunnel_hostname);
				if($records !== false && !empty($records)) {
					$record_id = $records[0]['id'];
				}
			}
		}
		if($record_id != '' && $zone_id != '') {
			$this->delete_dns_record($zone_id, $record_id);
		}

		//* Remove ingress rule
		$config = $this->get_tunnel_config();
		if($config !== false && isset($config['config']['ingress'])) {
			$ingress = $config['config']['ingress'];
			$new_ingress = array();
			foreach($ingress as $entry) {
				if(isset($entry['hostname']) && $entry['hostname'] == $hostname) continue;
				$new_ingress[] = $entry;
			}
			if(count($new_ingress) != count($ingress)) {
				$warp_routing = (isset($config['config']['warp_routing'])) ? $config['config']['warp_routing'] : array('enabled' => false);
				$this->put_tunnel_config($this->tunnel_id, $new_ingress, $warp_routing);
			}
		}

		return true;
	}

	//* Full resync: rebuild DNS + ingress for a list of hostnames
	public function sync_hostnames($hostnames) {
		$hostnames = array_values(array_unique(array_map('strtolower', array_map('trim', $hostnames))));
		$tunnel_hostname = $this->get_tunnel_hostname();
		if(!$tunnel_hostname) return false;

		//* Rebuild ingress completely
		$ingress = $this->build_ingress($hostnames);
		if(!$this->put_tunnel_config($this->tunnel_id, $ingress)) return false;

		//* Sync DNS records per zone
		$zones = array();
		foreach($hostnames as $h) {
			$clean = str_replace('*.', '', $h);
			if(!isset($zones[$clean])) {
				$zone = $this->find_zone($clean);
				if($zone) {
					$zones[$clean] = array('zone_id' => $zone['id'], 'hostnames' => array());
				}
			}
			if(isset($zones[$clean])) $zones[$clean]['hostnames'][] = $h;
		}

		foreach($zones as $zone) {
			$zone_id = $zone['zone_id'];
			$records = $this->list_dns_records($zone_id, '', 'CNAME', $tunnel_hostname);
			if($records === false) continue;
			$desired = $zone['hostnames'];

			//* Delete records we manage that are no longer desired
			foreach($records as $rec) {
				$rec_name = strtolower(rtrim($rec['name'], '.'));
				if(in_array($rec_name, $desired)) continue;
				$this->delete_dns_record($zone_id, $rec['id']);
			}

			//* Create missing records
			$existing = array();
			foreach($records as $rec) {
				$existing[] = strtolower(rtrim($rec['name'], '.'));
			}
			foreach($desired as $h) {
				if(in_array($h, $existing)) continue;
				$this->create_dns_record($zone_id, $h, $tunnel_hostname);
			}
		}

		return true;
	}

	private function base64url_decode($data) {
		return base64_decode(strtr($data, '-_', '+/'));
	}
}
