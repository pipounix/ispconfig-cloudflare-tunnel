<?php

$module["name"]   = "cloudflare";
$module["title"]   = "top_menu_cloudflare";
$module["template"]  = "module.tpl.htm";
$module["startpage"]  = "cloudflare/cloudflare_domain_list.php";
$module["tab_width"]    = '';
$module['order']    = '60';
$module['icon'] = 'icon icon-link';

$items[] = array( 'title'  => "Cloudflare Domains",
	'target'  => 'content',
	'link' => 'cloudflare/cloudflare_domain_list.php',
	'html_id' => 'cloudflare_domain_list');

$items[] = array( 'title'  => "Add Cloudflare Domain",
	'target'  => 'content',
	'link' => 'cloudflare/cloudflare_domain_edit.php',
	'html_id' => 'cloudflare_domain_edit');

$module["nav"][] = array( 'title' => 'Cloudflare Tunnel',
	'open'  => 1,
	'items' => $items);

unset($items);

if($_SESSION["s"]["user"]["typ"] == 'admin') {
	$items[] = array( 'title'  => "Tunnel Settings",
		'target'  => 'content',
		'link' => 'cloudflare/cloudflare_config.php',
		'html_id' => 'cloudflare_config');

	$module["nav"][] = array( 'title' => 'Settings',
		'open'  => 1,
		'items' => $items);

	unset($items);
}

?>
