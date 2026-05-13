<?php
$c=new mysqli('localhost','root','','negrospower2');
if($c->connect_error){ echo "CONNECT_ERR:". $c->connect_error ."\n"; exit(1); }
$s = $c->prepare('SELECT password FROM admins WHERE username = ? LIMIT 1');
if($s === false){ echo "PREPARE_ERR:" . $c->error . "\n"; exit(2); }
else { echo "PREPARE_OK\n"; }
?>