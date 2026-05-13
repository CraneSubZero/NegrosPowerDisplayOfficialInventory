<?php
// inc/item_datalists.php - shared datalists for item types and serial numbers
// Expects $item_types and $serials to be defined in the including scope.
?>
<datalist id="item-list">
<?php foreach($item_types as $t): ?>
  <option value="<?php echo htmlspecialchars($t); ?>">
<?php endforeach; ?>
</datalist>

<datalist id="serial-list">
<?php foreach($serials as $s): ?>
  <option value="<?php echo htmlspecialchars($s); ?>">
<?php endforeach; ?>
</datalist>
