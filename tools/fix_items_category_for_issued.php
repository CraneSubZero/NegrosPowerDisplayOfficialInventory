<?php
// tools/fix_items_category_for_issued.php
$cfg = require __DIR__ . '/../config.php';
$db = new mysqli($cfg['db_host'],$cfg['db_user'],$cfg['db_pass'],$cfg['db_name']);
if($db->connect_error){ echo "DB connect error: " . $db->connect_error . "\n"; exit(1); }
// find hardware category id
$hw_id = 0;
$res = $db->query("SELECT id FROM categories WHERE slug='hardware' LIMIT 1");
if($res && $r = $res->fetch_assoc()) $hw_id = (int)$r['id'];
if(!$hw_id){ echo "No hardware category found\n"; exit(1); }
// get recent issued_records
$rr = $db->query("SELECT id,item_id FROM issued_records ORDER BY id DESC LIMIT 10");
$changed = [];
if($rr){
  while($row = $rr->fetch_assoc()){
    $iid = (int)$row['item_id'];
    $ir = $db->query("SELECT id,category_id,item_type,serial_number FROM items WHERE id=". $iid ." LIMIT 1");
    if($ir && $it = $ir->fetch_assoc()){
      $cid = (int)$it['category_id'];
      if($cid !== $hw_id){
        // update
        $up = $db->prepare("UPDATE items SET category_id = ? WHERE id = ?");
        $up->bind_param('ii',$hw_id,$iid);
        $ok = $up->execute();
        $changed[] = ['item_id'=>$iid,'old_category'=>$cid,'new_category'=>$hw_id,'ok'=>$ok];
        $up->close();
      }
    }
  }
}
$db->close();
echo json_encode($changed, JSON_PRETTY_PRINT) . "\n";
?>