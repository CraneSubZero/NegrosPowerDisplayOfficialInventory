<?php
// Simple, safe file viewing wrapper that embeds files inside an HTML page
// so the site's favicon/logo is shown on the browser tab.

function bad_request($msg = 'Invalid file'){
  http_response_code(400);
  echo '<!doctype html><html><head><meta charset="utf-8"><title>Error</title></head><body><h2>'.htmlspecialchars($msg).'</h2></body></html>';
  exit;
}

if(empty($_GET['file'])) bad_request('No file specified');
$file = $_GET['file'];

// Basic sanitization: disallow remote URLs and null bytes
if(strpos($file, '\0') !== false) bad_request('Bad file');
if(preg_match('#^[a-z]+://#i', $file)) bad_request('Remote URLs not allowed');

// Prevent directory traversal by resolving realpath and ensuring it's inside project
$docroot = realpath(__DIR__);
$candidate = realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim($file, '/\\'));
if($candidate === false) bad_request('File not found');
if(strpos($candidate, $docroot) !== 0) bad_request('Access denied');

// Build a safe URL for embedding (relative to project dir)
$embedUrl = str_replace('\\', '/', substr($candidate, strlen($docroot) + 1));
if($embedUrl === false) $embedUrl = basename($candidate);

// Determine base URL for this script (handles project served from a subpath)
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
if($scriptDir === '' || $scriptDir === '.'){
  $iframeSrc = '/' . $embedUrl;
} else {
  $iframeSrc = $scriptDir . '/' . $embedUrl;
}

?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>View file - <?php echo htmlspecialchars(basename($candidate)); ?></title>
  <link rel="icon" type="image/png" href="assets/images/NegrosPowerimglogo.png">
  <style>
    html,body{height:100%;margin:0}
    body{font-family:system-ui,Segoe UI,Roboto,Helvetica,Arial;background:#fff;color:#111}
    /* Dark toolbar to emulate the PDF viewer header */
    .vf-header{background:#2f2f2f;color:#fff;display:flex;align-items:center;gap:14px;padding:10px 14px;box-shadow:0 2px 0 rgba(0,0,0,0.08)}
    .vf-header img{height:28px}
    .vf-title{font-weight:700}
    .vf-actions{margin-left:auto;display:flex;gap:10px;align-items:center}
    .vf-btn{background:transparent;border:none;color:#fff;padding:6px 8px;border-radius:6px;cursor:pointer}
    .vf-btn:hover{background:rgba(255,255,255,0.04)}
    .vf-btn a{color:inherit;text-decoration:none}
    main{height:calc(100% - 58px)}
    iframe{width:100%;height:100%;border:0;display:block}
  </style>
</head>
<body>
  <header class="vf-header">
    <img src="assets/images/NegrosPowerimglogo.png" alt="logo">
    <div class="vf-title"><?php echo htmlspecialchars(basename($candidate)); ?></div>
    <div class="vf-actions">
      <button class="vf-btn" id="btn-download" title="Download">
        <a id="download-link" href="<?php echo htmlspecialchars($iframeSrc); ?>" download>⬇</a>
      </button>
      <button class="vf-btn" id="btn-print" title="Print">🖨</button>
      <button class="vf-btn" id="btn-open" title="Open in new tab"><a id="open-link" href="<?php echo htmlspecialchars($iframeSrc); ?>" target="_blank">↗</a></button>
    </div>
  </header>
  <main>
    <iframe id="vf-iframe" src="<?php echo htmlspecialchars($iframeSrc); ?>" title="<?php echo htmlspecialchars(basename($candidate)); ?>"></iframe>
  </main>
  <script>
    (function(){
      var iframe = document.getElementById('vf-iframe');
      var btnPrint = document.getElementById('btn-print');
      var downloadLink = document.getElementById('download-link');
      var openLink = document.getElementById('open-link');
      // Ensure links point to same computed src
      var src = '<?php echo addslashes($iframeSrc); ?>';
      downloadLink.href = src;
      openLink.href = src;
      btnPrint.addEventListener('click', function(){
        try{
          iframe.contentWindow.focus();
          iframe.contentWindow.print();
        }catch(e){
          // fallback: open in new tab
          window.open(src, '_blank');
        }
      });
    })();
  </script>
</body>
</html>
