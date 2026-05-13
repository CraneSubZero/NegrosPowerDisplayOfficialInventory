<?php
// Small helper: perform a real GET to issued_edit.php to obtain CSRF + session
// then POST an edit to issued_actions.php?action=edit using the same cookie jar.
if(PHP_SAPI !== 'cli') die('Run from CLI');
$args = $argv;
array_shift($args);
$id = isset($args[0]) ? $args[0] : '1';
$cat = isset($args[1]) ? $args[1] : 'software';
$assignee = isset($args[2]) ? $args[2] : 'ANDY CARLO BESANA';
$base = 'http://localhost/NegrosPower';
$cookie = __DIR__ . '/cookiejar.txt';
// STEP 1: GET edit page to obtain CSRF token and verify page loads
$getUrl = $base . '/issued_edit.php?id=' . urlencode($id) . '&cat=' . urlencode($cat);
$ch = curl_init($getUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HEADER, true);
curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
$resp = curl_exec($ch);
if($resp === false){ echo "GET failed: " . curl_error($ch) . PHP_EOL; exit(2); }
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
if($httpCode !== 200){ echo "GET returned HTTP $httpCode\n"; }
// extract CSRF token from HTML
if(preg_match('/name="csrf_token" value="([a-f0-9]+)"/i',$resp,$m)){
  $token = $m[1];
  echo "Found CSRF token: $token\n";
} else {
  echo "Failed to find CSRF token in edit page. Aborting.\n"; exit(3);
}

// STEP 2: Build POST payload for edit (non-destructive text fields only)
$post = [
  'csrf_token' => $token,
  'ids' => $id,
  'cat' => $cat,
  'assignee_name' => $assignee,
  // include minimal fields that the handler expects; leave others empty
  'serial_number' => '',
  'item_type' => '',
  'status' => 'ONSITE'
];
$postUrl = $base . '/issued_actions.php?action=edit';
$ch = curl_init($postUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HEADER, true);
curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
$resp2 = curl_exec($ch);
if($resp2 === false){ echo "POST failed: " . curl_error($ch) . PHP_EOL; exit(4); }
$info = curl_getinfo($ch);
curl_close($ch);
echo "POST HTTP code: " . ($info['http_code'] ?? 'n/a') . PHP_EOL;
// show a short snippet of returned body
$body = $resp2;
if(strlen($body) > 800) $body = substr($body,0,800) . "\n... (truncated)";
echo "Response body snippet:\n" . $body . PHP_EOL;

// STEP 3: fetch the dashboard software view to show updated assignee
$swUrl = $base . '/dashboard.php?cat=software&view=onsite';
$ch = curl_init($swUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
$sw = curl_exec($ch);
$sc = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
if($sc !== 200){ echo "Dashboard fetch returned HTTP $sc\n"; }
// try to find the row for the id by locating data-id attribute in software view (view-cell) or assignee text
if(preg_match('/data-id="' . preg_quote($id, '/') . '"[\s\S]*?<td[^>]*>\s*([^<]+)\s*<\/td>/i',$sw,$mm)){
  echo "Found row snippet: " . trim($mm[1]) . PHP_EOL;
} else {
  // fallback: search for assignee text
  if(stripos($sw, $assignee) !== false) echo "Assignee appears on dashboard: $assignee\n"; else echo "Updated assignee not found in dashboard HTML (search failed).\n";
}

echo "Done. Cookie jar: $cookie\n";
