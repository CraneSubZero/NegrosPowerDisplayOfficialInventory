document.addEventListener('DOMContentLoaded', function(){
  // Debug: quick confirmation that this file executed in the page
  try{
    console.log('assets/js/main.js: loaded');
    var _dbg = document.createElement('div');
    _dbg.id = 'np-debug-banner';
    _dbg.textContent = 'main.js loaded';
    _dbg.style.position = 'fixed';
    _dbg.style.right = '12px';
    _dbg.style.top = '12px';
    _dbg.style.background = '#fffbcc';
    _dbg.style.color = '#222';
    _dbg.style.padding = '6px 10px';
    _dbg.style.border = '1px solid #ffd24d';
    _dbg.style.borderRadius = '6px';
    _dbg.style.boxShadow = '0 2px 6px rgba(0,0,0,0.08)';
    _dbg.style.zIndex = 99999;
    _dbg.style.fontSize = '12px';
    document.addEventListener('DOMContentLoaded', function(){ try{ document.body.appendChild(_dbg); setTimeout(function(){ if(_dbg && _dbg.parentNode) _dbg.parentNode.removeChild(_dbg); }, 2700); }catch(e){} });
  }catch(e){ console && console.error && console.error('debug banner failed', e); }

  var form = document.getElementById('loginForm');
  if(form){
    form.addEventListener('submit', function(e){
      e.preventDefault();
      try{
        var backdrop = document.getElementById('np-save-backdrop');
        var inUser = document.getElementById('np-save-username');
        var inPw = document.getElementById('np-save-password');
        var u = form.querySelector('input[name="username"]');
        var p = form.querySelector('input[name="password"]');
        if(!backdrop || !inUser || !inPw || !u || !p){
          // fallback: submit directly
          form.submit();
          return;
        }
        // populate modal fields
        inUser.value = u.value || '';
        inPw.value = p.value || '';
        // show modal in SAVE mode
        showSaveModal();

        function cleanupSave(){ try{ document.getElementById('np-save-action').removeEventListener('click', onSave); document.getElementById('np-save-never').removeEventListener('click', onNever); document.getElementById('np-save-close').removeEventListener('click', onNever); document.removeEventListener('keydown', onKeySave); }catch(e){} }
        function hideSave(){ var b = document.getElementById('np-save-backdrop'); if(b){ b.style.display = 'none'; b.setAttribute('aria-hidden','true'); } cleanupSave(); }
        function onSave(e){ e && e.preventDefault(); try{ var cred = { username: u.value || '', password: p.value || '', saved_at: Date.now() }; localStorage.setItem('np_saved_credentials', JSON.stringify(cred)); localStorage.removeItem('np_never_save_demo'); console && console.log && console.log('Saved credentials to np_saved_credentials'); }catch(e){} hideSave(); form.submit(); }
        function onNever(e){ e && e.preventDefault(); try{ localStorage.setItem('np_never_save_demo', '1'); }catch(e){} hideSave(); form.submit(); }
        function onKeySave(ev){ if(ev.key === 'Escape') onNever(); }

        document.getElementById('np-save-action').addEventListener('click', onSave);
        document.getElementById('np-save-never').addEventListener('click', onNever);
        document.getElementById('np-save-close').addEventListener('click', onNever);
        document.addEventListener('keydown', onKeySave);
      }catch(err){ console && console.error && console.error('save modal failed', err); form.submit(); }
    });
  }

  var toggle = document.getElementById('togglePw');
  var pw = document.getElementById('password');
  if(toggle && pw){
    toggle.addEventListener('click', function(){
      if(pw.type === 'password') pw.type = 'text';
      else pw.type = 'password';
    });
  }

  // sidebar submenu toggle (click-friendly for mobile)
  var toggles = document.querySelectorAll('.submenu-toggle');
  toggles.forEach(function(t){
    t.addEventListener('click', function(e){
      // find the closest .has-sub parent
      var parent = t.closest('.has-sub');
      if(!parent) return;
      // toggle open class
      parent.classList.toggle('open');
      e.stopPropagation();
    });
  });
  // close submenus when clicking outside
  document.addEventListener('click', function(e){
    document.querySelectorAll('.has-sub.open').forEach(function(h){
      if(!h.contains(e.target)) h.classList.remove('open');
    });
  });

  // sidebar collapse toggle (persist in localStorage)
  var sidebarToggle = document.getElementById('sidebar-toggle');
  function setSidebarState(collapsed){
    var body = document.body;
    var side = document.querySelector('.sidebar');
    if(!side) return;
    if(collapsed){
      side.classList.add('collapsed'); body.classList.add('sidebar-collapsed');
    } else { side.classList.remove('collapsed'); body.classList.remove('sidebar-collapsed'); }
  }
  // restore
  try{ var initial = localStorage.getItem('np_sidebar_collapsed'); if(initial === '1') setSidebarState(true); }catch(e){}
  if(sidebarToggle){
    sidebarToggle.addEventListener('click', function(e){
      var side = document.querySelector('.sidebar'); if(!side) return;
      var mqMobile = window.matchMedia && window.matchMedia('(max-width:700px)');
      // On small screens toggle overlay/open; on desktop toggle collapse
      if(mqMobile && mqMobile.matches){
        var opened = side.classList.toggle('open');
        if(opened){ side.classList.remove('hidden'); document.body.classList.add('sidebar-open'); sidebarToggle.setAttribute('aria-expanded','true'); }
        else { side.classList.add('hidden'); document.body.classList.remove('sidebar-open'); sidebarToggle.setAttribute('aria-expanded','false'); }
      } else {
        var c = side.classList.toggle('collapsed'); document.body.classList.toggle('sidebar-collapsed');
        try{ localStorage.setItem('np_sidebar_collapsed', c? '1':'0'); }catch(e){}
      }
      e.preventDefault();
    });
  }

  // Close mobile sidebar when clicking outside or pressing Escape
  document.addEventListener('click', function(e){
    try{
      if(document.body.classList.contains('sidebar-open')){
        var side = document.querySelector('.sidebar');
        var toggleBtn = document.getElementById('sidebar-toggle');
        if(side && !side.contains(e.target) && !(toggleBtn && toggleBtn.contains(e.target))){
          side.classList.remove('open'); side.classList.add('hidden'); document.body.classList.remove('sidebar-open'); if(toggleBtn) toggleBtn.setAttribute('aria-expanded','false');
        }
      }
    }catch(_){ }
  });
  document.addEventListener('keydown', function(e){ if(e.key === 'Escape' && document.body.classList.contains('sidebar-open')){ var side=document.querySelector('.sidebar'); if(side){ side.classList.remove('open'); side.classList.add('hidden'); } document.body.classList.remove('sidebar-open'); var toggleBtn=document.getElementById('sidebar-toggle'); if(toggleBtn) toggleBtn.setAttribute('aria-expanded','false'); } });

  // Auto-collapse sidebar when focusing form controls (desktop only)
  (function(){
    var mq = window.matchMedia && window.matchMedia('(min-width:900px)');
    function isFormControl(el){ if(!el) return false; return /^(?:input|textarea|select)$/.test(el.tagName.toLowerCase()) || el.isContentEditable; }
    function setAutoCollapsed(on){ try{ if(on) document.body.classList.add('sidebar-collapsed'); else document.body.classList.remove('sidebar-collapsed'); }catch(e){} }
    document.addEventListener('focusin', function(e){ if(!mq || (mq && mq.matches)){ if(isFormControl(e.target)) setAutoCollapsed(true); } });
    document.addEventListener('focusout', function(e){ if(!mq || (mq && mq.matches)){ // defer to allow focus to move
      setTimeout(function(){ var af = document.activeElement; if(!isFormControl(af)) setAutoCollapsed(false); }, 0);
    } });
  })();

  // Fully hide sidebar on specific pages (add/edit) or programmatically
  (function(){
    function setSidebarHidden(h){ try{ if(h) document.body.classList.add('sidebar-hidden'); else document.body.classList.remove('sidebar-hidden'); }catch(e){} }
    // hide by default on add/edit pages
    try{
      var p = window.location.pathname || '';
      if(p.indexOf('issued_add.php') !== -1 || p.indexOf('issued_edit.php') !== -1){ setSidebarHidden(true); }
    }catch(e){}
    // also hide while form controls are focused (stronger than collapsed)
    var mq2 = window.matchMedia && window.matchMedia('(min-width:900px)');
    document.addEventListener('focusin', function(e){ if(!mq2 || (mq2 && mq2.matches)){ if(/^(?:input|textarea|select)$/.test((e.target||{}).tagName || '').toLowerCase()) setSidebarHidden(true); } });
    document.addEventListener('focusout', function(e){ if(!mq2 || (mq2 && mq2.matches)){ setTimeout(function(){ var af = document.activeElement; var tag = (af && af.tagName || '').toLowerCase(); if(tag !== 'input' && tag !== 'textarea' && tag !== 'select') setSidebarHidden(false); }, 0); } });
  })();

  // row selection & action buttons for issued list
  var selectAll = document.getElementById('select-all');
  // support multiple edit buttons rendered with class="btn-edit" (dashboard may render several)
  var btnEdits = document.querySelectorAll('.btn-edit');
  var btnUpdate = document.getElementById('btn-update');
  var btnDelete = document.getElementById('btn-delete');
  var deleteForm = document.getElementById('delete-form');
  var deleteIds = document.getElementById('delete-ids');

  function updateActionState(){
    var checked = Array.from(document.querySelectorAll('.row-select:checked')).map(function(cb){return cb.value});
    if(deleteIds) deleteIds.value = checked.join(',');
    console.log('updateActionState: selected=', checked);
    if(btnEdits && btnEdits.length){ Array.from(btnEdits).forEach(function(be){ try{ be.disabled = (checked.length !== 1); }catch(_){}}); }
    if(btnUpdate) btnUpdate.disabled = (checked.length < 1);
    if(btnDelete) btnDelete.disabled = (checked.length < 1);
  }

  if(selectAll){
    selectAll.addEventListener('change', function(){
      var boxes = document.querySelectorAll('.row-select');
      boxes.forEach(function(cb){ cb.checked = selectAll.checked; });
      updateActionState();
    });
  }

  document.addEventListener('change', function(e){
    if(e.target && e.target.classList && e.target.classList.contains('row-select')){
      console.log('row-select change', e.target.value, e.target.checked);
      // highlight row for visual feedback
      try{
        var tr = e.target.closest('tr');
        if(tr){
          if(e.target.checked){
            tr.classList.add('row-selected');
            try{
              // Add inline styles as a robust fallback for browsers/extensions that override CSS
              var isFuturisticLight = document.body.classList.contains('futuristic') && !document.body.classList.contains('dark-mode');
              if(isFuturisticLight){
                Array.from(tr.querySelectorAll('td')).forEach(function(td){
                  td.style.backgroundColor = 'rgba(235,255,242,0.92)';
                  td.style.color = '#062814';
                });
              }
            }catch(_){ }
          } else {
            tr.classList.remove('row-selected');
            try{ Array.from(tr.querySelectorAll('td')).forEach(function(td){ td.style.backgroundColor = ''; td.style.color = ''; }); }catch(_){ }
          }
        }
      }catch(_){}
      updateActionState();
      // sync select-all
      var boxes = document.querySelectorAll('.row-select');
      if(boxes.length){
        var all = Array.from(boxes).every(function(b){ return b.checked; });
        if(selectAll) selectAll.checked = all;
      }
    }
  });

  if(btnEdits && btnEdits.length){
    Array.from(btnEdits).forEach(function(btnEdit){
      btnEdit.addEventListener('click', function(){
        var checked = Array.from(document.querySelectorAll('.row-select:checked')).map(function(cb){return cb.value});
        if(checked.length === 1){
          var catInput = document.querySelector('input[name="cat"]');
          var viewInput = document.querySelector('input[name="view"]');
          var curCat = catInput ? catInput.value : '';
          var curView = viewInput ? viewInput.value : '';
          var url = 'issued_edit.php?id=' + encodeURIComponent(checked[0]);
          if(curCat) url += '&cat=' + encodeURIComponent(curCat);
          if(curView) url += '&view=' + encodeURIComponent(curView);
          window.location.href = url;
        }
      });
    });
  }

  if(btnUpdate){
    btnUpdate.addEventListener('click', function(){
      var checked = Array.from(document.querySelectorAll('.row-select:checked')).map(function(cb){return cb.value});
      if(checked.length > 0){
        var catInput = document.querySelector('input[name="cat"]');
        var viewInput = document.querySelector('input[name="view"]');
        var curCat = catInput ? catInput.value : '';
        var curView = viewInput ? viewInput.value : '';
        var url = 'issued_edit.php?ids=' + encodeURIComponent(checked.join(','));
        if(curCat) url += '&cat=' + encodeURIComponent(curCat);
        if(curView) url += '&view=' + encodeURIComponent(curView);
        window.location.href = url;
      }
    });
  }

  // Runtime: enforce inner horizontal scroll + table spacing for panels
  try{
    function applyInnerScrollStyles(){
      var wrappers = document.querySelectorAll('.table-wrap.inner-scroll');
      wrappers.forEach(function(w){
        try{
          w.style.overflowX = 'auto';
          w.style.paddingBottom = '18px';
          var dr = w.querySelector('.detail-wrap');
          if(dr){ dr.style.overflowX = 'auto'; dr.style.paddingBottom = '14px'; }
          var tbl = w.querySelector('.detail-wrap .detail-table') || w.querySelector('.detail-table');
          if(tbl){ tbl.style.width = 'max-content'; tbl.style.minWidth = '100%'; tbl.style.tableLayout = 'auto';
            Array.from(tbl.querySelectorAll('thead th, tbody td')).forEach(function(cell){ cell.style.whiteSpace = 'nowrap'; cell.style.padding = '14px 18px'; });
          }
          console.log('applyInnerScrollStyles: applied to', w);
        }catch(e){ /* ignore per-row errors */ }
      });
    }
    // run after DOM ready and again on load (covers deferred content)
    applyInnerScrollStyles();
    window.addEventListener('load', applyInnerScrollStyles);
  }catch(e){ console && console.error && console.error('applyInnerScrollStyles failed', e); }

  // Dark mode toggle: persist in localStorage
  try{
    var darkToggleButtons = document.querySelectorAll('#dark-toggle');
    function setDarkMode(on){ try{ if(on) document.body.classList.add('dark-mode'); else document.body.classList.remove('dark-mode'); }catch(e){} }
    var saved = null;
    try{ saved = localStorage.getItem('np_dark_mode'); }catch(e){}
    if(saved === '1') setDarkMode(true);
    function updateToggleUI(btn, is){ try{ btn.setAttribute('aria-pressed', is ? 'true' : 'false'); var lbl = btn.querySelector('span'); if(lbl) lbl.textContent = is ? 'Light' : 'Dark'; }catch(e){} }
    if(darkToggleButtons && darkToggleButtons.length){
      darkToggleButtons.forEach(function(darkToggle){
        // ensure initial UI state
        updateToggleUI(darkToggle, document.body.classList.contains('dark-mode'));
        darkToggle.addEventListener('click', function(e){
          var is = document.body.classList.toggle('dark-mode');
          try{ localStorage.setItem('np_dark_mode', is? '1':'0'); }catch(e){}
          // update all toggle buttons
          darkToggleButtons.forEach(function(b){ updateToggleUI(b, is); });
        });
      });
    }
  }catch(e){ console && console.error && console.error('dark-mode init failed', e); }

  // On page load: if saved credentials exist, prompt to restore (unless user opted out)
  // Only run this logic on the login page (login form must be present)
  try{
    if(document.getElementById('loginForm')){
      var saved = null;
      try{ saved = localStorage.getItem('np_saved_credentials'); }catch(e){ saved = null; }
      var optedOut = null;
      try{ optedOut = localStorage.getItem('np_never_save_demo'); }catch(e){ optedOut = null; }
      if(saved && !optedOut){
        var cred = null;
        try{ cred = JSON.parse(saved); }catch(e){ cred = null; }
        if(cred && (cred.username || cred.password)){
          // populate modal fields and show in RESTORE mode
          var backdrop = document.getElementById('np-save-backdrop');
          var inUser = document.getElementById('np-save-username');
          var inPw = document.getElementById('np-save-password');
          if(backdrop && inUser && inPw){
            inUser.value = cred.username || '';
            inPw.value = cred.password || '';
            // change button labels for restore
            var actionBtn = document.getElementById('np-save-action');
            var neverBtn = document.getElementById('np-save-never');
            if(actionBtn) actionBtn.textContent = 'Use';
            if(neverBtn) neverBtn.textContent = 'Remove';
            backdrop.style.display = 'flex'; backdrop.setAttribute('aria-hidden','false');

            function cleanupRestore(){ try{ if(actionBtn) actionBtn.removeEventListener('click', onUse); if(neverBtn) neverBtn.removeEventListener('click', onRemove); document.getElementById('np-save-close').removeEventListener('click', onRemove); document.removeEventListener('keydown', onKeyRestore); }catch(e){} }
            function hideRestore(){ backdrop.style.display = 'none'; backdrop.setAttribute('aria-hidden','true'); cleanupRestore(); }
            function onUse(e){ e && e.preventDefault(); try{ var f = document.getElementById('loginForm'); if(f){ var u = f.querySelector('input[name="username"]'); var p = f.querySelector('input[name="password"]'); if(u) u.value = cred.username || ''; if(p) p.value = cred.password || ''; } }catch(e){} hideRestore(); }
            function onRemove(e){ e && e.preventDefault(); try{ localStorage.removeItem('np_saved_credentials'); localStorage.setItem('np_never_save_demo','1'); }catch(e){} hideRestore(); }
            function onKeyRestore(ev){ if(ev.key === 'Escape') onRemove(); }

            if(actionBtn) actionBtn.addEventListener('click', onUse);
            if(neverBtn) neverBtn.addEventListener('click', onRemove);
            document.getElementById('np-save-close').addEventListener('click', onRemove);
            document.addEventListener('keydown', onKeyRestore);
          }
        }
      }
    }
  }catch(e){ /* ignore */ }

  // Generic confirm modal helper (animated, supports dark mode)
  try{
    var confirmModal = document.getElementById('confirm-modal');
    var confirmTitle = confirmModal ? confirmModal.querySelector('#confirm-modal-title') : null;
    var confirmBody = confirmModal ? confirmModal.querySelector('#confirm-modal-body') : null;
    var confirmClose = confirmModal ? confirmModal.querySelector('.confirm-close') : null;
    var confirmCancel = confirmModal ? confirmModal.querySelector('.confirm-cancel') : null;
    var confirmAction = confirmModal ? confirmModal.querySelector('.confirm-action') : null;

    function showConfirm(opts){
      if(!confirmModal) return;
      opts = opts || {};
      confirmTitle && (confirmTitle.textContent = opts.title || 'Confirm');
      confirmBody && (confirmBody.textContent = opts.message || 'Are you sure?');
      if(confirmAction){
        confirmAction.textContent = opts.confirmText || 'Confirm';
        if(opts.href) confirmAction.setAttribute('href', opts.href);
        else confirmAction.setAttribute('href','#');
      }
      confirmModal.setAttribute('aria-hidden','false');
      // attach callback
      if(opts.onConfirm && typeof opts.onConfirm === 'function'){
        var handler = function(e){ e.preventDefault(); hideConfirm(); opts.onConfirm(); };
        confirmAction.__handler = handler;
        confirmAction.addEventListener('click', handler);
      }
      // store passive navigation if href provided and no callback
    }
    function hideConfirm(){
      if(!confirmModal) return;
      confirmModal.setAttribute('aria-hidden','true');
      // cleanup any attached handler
      if(confirmAction && confirmAction.__handler){ try{ confirmAction.removeEventListener('click', confirmAction.__handler); }catch(_){ } delete confirmAction.__handler; }
    }

    // wire UI: open modal for logout link
    document.addEventListener('click', function(e){
      var a = e.target.closest && e.target.closest('.logout-link');
      if(a){ e.preventDefault(); showConfirm({ title: 'Confirm Logout', message: 'Are you sure you want to logout?', confirmText: 'Logout', href: a.href }); }
    });

    // close handlers
    if(confirmClose) confirmClose.addEventListener('click', function(e){ e.preventDefault(); hideConfirm(); });
    if(confirmCancel) confirmCancel.addEventListener('click', function(e){ e.preventDefault(); hideConfirm(); });
    document.addEventListener('keydown', function(e){ if(e.key === 'Escape') hideConfirm(); });
    if(confirmModal){ confirmModal.addEventListener('click', function(e){ if(e.target === confirmModal) hideConfirm(); }); }

    // replace simple confirm for forms: use modal and call form.submit() on confirm
    var editForm = document.getElementById('issued-edit-form');
    var addForm = document.getElementById('issued-add-form');
    if(editForm){ editForm.addEventListener('submit', function(e){ e.preventDefault(); showConfirm({ title: 'Confirm Changes', message: 'Are you sure you want to commit these changes?', confirmText: 'Save', onConfirm: function(){ editForm.submit(); } }); }); }
    if(addForm){ addForm.addEventListener('submit', function(e){ e.preventDefault(); showConfirm({ title: 'Confirm Add', message: 'Are you sure you want to commit these changes?', confirmText: 'Add', onConfirm: function(){ addForm.submit(); } }); }); }
    if(deleteForm){ deleteForm.addEventListener('submit', function(e){ e.preventDefault(); showConfirm({ title: 'Confirm Delete', message: 'Are you sure you want to delete selected records?', confirmText: 'Delete', onConfirm: function(){ deleteForm.submit(); } }); }); }
    // Attach confirm modal to any form with class 'confirm-delete-form' (e.g. admin user delete)
    try{
      var confirmDeleteForms = document.querySelectorAll('.confirm-delete-form');
      confirmDeleteForms.forEach(function(f){
        f.addEventListener('submit', function(e){
          e.preventDefault();
          var uname = f.getAttribute('data-username') || '';
          var msg = 'Are you sure you want to delete this user' + (uname ? (' "' + uname + '"') : '') + '?';
          showConfirm({ title: 'Confirm Delete', message: msg, confirmText: 'Delete', onConfirm: function(){ f.submit(); } });
        });
      });
    }catch(iv){ /* ignore */ }
    // Attach confirm modal to admin create form(s) — validate first, then show modal
    try{
      var createForms = document.querySelectorAll('.confirm-create-form');
      createForms.forEach(function(f){
        f.addEventListener('submit', function(e){
          e.preventDefault();

          // Run native HTML5 validation first (if supported)
          if(typeof f.checkValidity === 'function' && !f.checkValidity()){
            try{ if(typeof f.reportValidity === 'function'){ f.reportValidity(); } }catch(_){ }
            return;
          }

          // Custom: ensure password and confirm_password match when present
          try{
            var pw = f.querySelector('input[name="password"]');
            var cpw = f.querySelector('input[name="confirm_password"]');
            if(pw && cpw){
              if(pw.value !== cpw.value){
                if(typeof cpw.setCustomValidity === 'function'){
                  cpw.setCustomValidity('Passwords do not match');
                  try{ if(typeof cpw.reportValidity === 'function') cpw.reportValidity(); }catch(_){ }
                  // reset customValidity so subsequent edits behave normally
                  cpw.setCustomValidity('');
                } else {
                  alert('Passwords do not match');
                }
                return;
              }
            }
          }catch(_e){ /* ignore validation errors */ }

          var u = f.querySelector('input[name="username"]');
          var msg = 'You want to create this user now' + (u && u.value ? (': "' + u.value + '"') : '?');
          showConfirm({ title: 'Confirm Create', message: msg, confirmText: 'Create', onConfirm: function(){ f.submit(); } });
        });
      });
    }catch(iv2){ /* ignore */ }
  }catch(e){ /* ignore */ }

  // Confirm commit for edit/add forms
  try{
    var confirmMsg = 'Are you sure you want to commit these changes?';
    var editForm = document.getElementById('issued-edit-form');
    var addForm = document.getElementById('issued-add-form');
    if(editForm){ editForm.addEventListener('submit', function(e){ if(!confirm(confirmMsg)){ e.preventDefault(); return false; } }); }
    if(addForm){ addForm.addEventListener('submit', function(e){ if(!confirm(confirmMsg)){ e.preventDefault(); return false; } }); }
    if(deleteForm){ deleteForm.addEventListener('submit', function(e){ if(!confirm('Are you sure you want to delete selected records?')){ e.preventDefault(); return false; } }); }
  }catch(e){ /* ignore */ }

  // Realtime clock in topbar (adds to .dash-topbar when present)
  try{
    function initClock(){
      var bar = document.querySelector('.dash-topbar');
      if(!bar) return;
      var inner = bar.querySelector('.topbar-inner') || bar;
      var wrap = inner.querySelector('.np-clock');
      if(!wrap){ wrap = document.createElement('div'); wrap.className = 'np-clock'; wrap.style.marginLeft = '12px'; wrap.style.fontSize = '14px'; wrap.style.fontWeight = '600'; inner.appendChild(wrap); }
      function pad(n){ return n < 10 ? '0'+n : n; }
      function updateClock(){ var d = new Date(); var s = d.toLocaleDateString() + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds()); wrap.textContent = s; }
      updateClock(); setInterval(updateClock, 1000);
    }
    initClock();
  }catch(e){ console && console.error && console.error('clock init failed', e); }
});
