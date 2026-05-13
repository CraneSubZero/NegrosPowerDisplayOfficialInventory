<?php
// Sidebar include: expects optional $cat and $view variables and uses basename to detect current page
$curFile = basename($_SERVER['PHP_SELF']);
$cat = isset($cat) ? $cat : (isset($_GET['cat']) ? trim($_GET['cat']) : '');
$view = isset($view) ? $view : (isset($_GET['view']) ? trim($_GET['view']) : '');
?>
<aside class="sidebar">
  <div class="sidebar-brand"><span class="brand-icon" aria-hidden="true"></span><span class="brand-text">INVENTORY</span></div>
  <nav class="side-nav">
    <a href="dashboard.php" class="nav-home-link" title="Home"><span class="nav-icon nav-home" aria-hidden="true"></span><span>Home</span></a>
    <?php if(isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
    <div class="has-sub<?php echo (in_array($curFile, ['admin.php','admin_create.php']) ? ' open' : ''); ?>">
      <a class="submenu-toggle" title="Admin"><span class="nav-icon nav-user" aria-hidden="true"></span><span>Admin</span></a>
      <div class="submenu">
        <a href="admin.php" title="Settings"><span class="nav-icon nav-settings" aria-hidden="true"></span><span>Settings</span></a>
        <a href="admin_create.php" title="Create Account"><span class="nav-icon nav-add" aria-hidden="true"></span><span>Create Account</span></a>
        <a href="admin_locks.php" title="Auth Locks" class="<?php echo ($curFile === 'admin_locks.php') ? 'active' : ''; ?>"><span class="nav-icon"><img src="assets/images/icons/icon-key.svg" class="svg-icon" alt="Auth Locks"></span><span>Auth Locks</span></a>
      </div>
    </div>
    <?php endif; ?>
    <div class="has-sub<?php echo ($cat !== '') ? ' open' : ''; ?>">
      <a class="submenu-toggle" title="Categories"><span class="nav-icon nav-cats" aria-hidden="true"></span><span>Categories</span></a>
      <div class="submenu">
        <div class="has-sub<?php echo ($cat === 'hardware') ? ' open' : ''; ?>">
          <a class="submenu-toggle" title="Hardware">Hardware</a>
          <div class="submenu">
            <a href="dashboard.php?cat=hardware&view=issued" title="Issued" class="<?php echo ($cat==='hardware' && $view==='issued') ? 'active' : ''; ?>"><span class="nav-icon"><img src="assets/images/icons/icon-laptop.svg" class="svg-icon" alt="Issued"></span><span>Issued</span></a>
            <a href="dashboard.php?cat=hardware&view=returned" title="Returned / On Stock" class="<?php echo ($cat==='hardware' && $view==='returned') ? 'active' : ''; ?>"><span class="nav-icon"><img src="assets/images/icons/icon-rotate.svg" class="svg-icon" alt="Returned"></span><span>Returned / On Stock</span></a>
            <a href="dashboard.php?cat=hardware&view=borrowed" title="Borrowed" class="<?php echo ($cat==='hardware' && $view==='borrowed') ? 'active' : ''; ?>"><span class="nav-icon"><img src="assets/images/icons/icon-sync.svg" class="svg-icon" alt="Borrowed"></span><span>Borrowed</span></a>
            <a href="dashboard.php?cat=hardware&view=onsite" title="On-Site" class="<?php echo ($cat==='hardware' && $view==='onsite') ? 'active' : ''; ?>"><span class="nav-icon"><img src="assets/images/icons/icon-building.svg" class="svg-icon" alt="On-site"></span><span>On-Site</span></a>
          </div>
        </div>

        <div class="has-sub<?php echo ($cat === 'software') ? ' open' : ''; ?>">
          <a class="submenu-toggle" title="Software">Software</a>
          <div class="submenu">
            <a href="dashboard.php?cat=software&view=onsite" title="On-Site" class="<?php echo ($cat==='software' && $view==='onsite') ? 'active' : ''; ?>"><span class="nav-icon"><img src="assets/images/icons/icon-code.svg" class="svg-icon" alt="Software"></span><span>On-Site</span></a>
          </div>
        </div>

        <div class="has-sub<?php echo ($cat === 'contracts') ? ' open' : ''; ?>">
          <a class="submenu-toggle" title="Contracts">Contracts</a>
          <div class="submenu">
            <a href="dashboard.php?cat=contracts&view=onsite" title="On-Site" class="<?php echo ($cat==='contracts' && $view==='onsite') ? 'active' : ''; ?>"><span class="nav-icon"><img src="assets/images/icons/icon-doc.svg" class="svg-icon" alt="Contracts"></span><span>On-Site</span></a>
          </div>
        </div>
      </div>
    </div>

    <a href="logout.php" title="Logout" class="logout-link"><span class="nav-icon nav-logout" aria-hidden="true"></span><span>Logout</span></a>
  </nav>
  </aside>

<!-- Generic confirm modal (used for logout / commit / delete) placed after sidebar to avoid stacking context issues -->
<div class="confirm-modal" id="confirm-modal" aria-hidden="true" role="dialog" aria-labelledby="confirm-modal-title">
  <div class="confirm-modal-inner" role="document">
    <div class="confirm-modal-header">
      <strong id="confirm-modal-title">Confirm</strong>
      <button class="confirm-close" aria-label="Close">×</button>
    </div>
    <div class="confirm-modal-body" id="confirm-modal-body">Are you sure?</div>
    <div class="confirm-modal-actions">
      <button class="btn light confirm-cancel">Cancel</button>
      <a href="#" class="btn confirm-action">Confirm</a>
    </div>
  </div>
</div>
