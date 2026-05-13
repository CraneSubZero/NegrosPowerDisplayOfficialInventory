<?php
// Dry-run simulator for issued_actions.php edit handler
// This script does NOT perform any DB operations. It shows normalized/parsed values
// Usage: php tools/test_form_sim.php

// Simulate form POST payload
$_POST = [
  'csrf_token' => 'dummy',
  'action' => 'edit',
  'cat' => 'software', // change to 'hardware' or 'contracts' to test other paths
  'ids' => '2',
  'status' => 'ONSITE',
  'assignee_name' => 'Andy Carlo Besana',
  'group_name' => 'NDOG',
  'date_issued' => '2026-01-22',
  'date_borrowed' => '',
  'due_date' => '',
  'employee_id' => 'EMP123',
  'branch' => 'BACOLOD',
  'condition_note' => 'GOOD',
  'serial_number' => '575-30362677',
  'item_type' => 'AUTOCAD',
  'department' => 'NDOG',
  'division' => 'TECHNICAL SERVICES',
  'expiry_date' => '2028-05-29',
  'license' => '575-30362677',
  'project_name' => '',
  'description' => '',
  'vendor' => '',
  'contract_date' => '',
  'end_date' => ''
];

// Mimic extraction logic from issued_actions.php (edit path)
$cat = isset($_REQUEST['cat']) ? trim($_REQUEST['cat']) : (isset($_POST['cat']) ? trim($_POST['cat']) : 'hardware');
$ids = isset($_POST['ids']) ? trim($_POST['ids']) : '';
$arr = array_values(array_filter(array_map('intval', explode(',', $ids))));

$status = isset($_POST['status']) ? $_POST['status'] : null;
$assignee = isset($_POST['assignee_name']) ? trim($_POST['assignee_name']) : null;
$group = isset($_POST['group_name']) ? trim($_POST['group_name']) : null;
$date_issued = isset($_POST['date_issued']) && $_POST['date_issued'] !== '' ? $_POST['date_issued'] : null;
$date_borrowed = isset($_POST['date_borrowed']) && $_POST['date_borrowed'] !== '' ? $_POST['date_borrowed'] : null;
$due_date = isset($_POST['due_date']) && $_POST['due_date'] !== '' ? $_POST['due_date'] : null;
$employee_id = isset($_POST['employee_id']) ? trim($_POST['employee_id']) : null;
$branch = isset($_POST['branch']) ? trim($_POST['branch']) : null;
$condition = isset($_POST['condition_note']) ? trim($_POST['condition_note']) : null;

// item / category-specific posted fields
$serial = isset($_POST['serial_number']) ? trim($_POST['serial_number']) : null;
$item_type = isset($_POST['item_type']) ? trim($_POST['item_type']) : null;
$department = isset($_POST['department']) ? trim($_POST['department']) : null;
$division = isset($_POST['division']) ? trim($_POST['division']) : null;
// software-specific
$expiry_date = isset($_POST['expiry_date']) ? trim($_POST['expiry_date']) : null;
$license_info = isset($_POST['license']) ? trim($_POST['license']) : null;
// contract-specific
$project_name = isset($_POST['project_name']) ? trim($_POST['project_name']) : null;
$contract_desc = isset($_POST['description']) ? trim($_POST['description']) : null;
$vendor = isset($_POST['vendor']) ? trim($_POST['vendor']) : null;
$contract_date = isset($_POST['contract_date']) && $_POST['contract_date'] !== '' ? $_POST['contract_date'] : null;
$end_date = isset($_POST['end_date']) && $_POST['end_date'] !== '' ? $_POST['end_date'] : null;

// normalize assignee casing for edits
if($assignee !== null && $assignee !== ''){ $assignee_norm = mb_strtoupper($assignee, 'UTF-8'); } else { $assignee_norm = $assignee; }

echo "Simulated edit dry-run\n";
echo "Category: $cat\n";
echo "IDs: " . implode(',', $arr) . "\n";
echo "Original Assignee: '" . (isset($_POST['assignee_name'])?$_POST['assignee_name']:'') . "'\n";
echo "Normalized Assignee: '" . $assignee_norm . "'\n";

if($cat === 'software'){
  echo "Branch/Condition fields: HIDDEN for software (front-end)\n";
  echo "Software update values that would be sent to software_onsite:\n";
  $vals = [
    'serial_number' => $serial,
    'assignee_name' => $assignee_norm,
    'group' => $group,
    'department' => $department,
    'division' => $division,
    'date_issued' => $date_issued,
    'date_borrowed' => $date_borrowed,
    'due_date' => $due_date,
    'file' => '(file_path if uploaded)'
  ];
  print_r($vals);
} elseif($cat === 'contracts'){
  echo "Branch/Condition fields: Contracts use their own table; Branch/Condition not used here (front-end)\n";
  $vals = [
    'project_name' => $project_name,
    'description' => $contract_desc,
    'vendor' => $vendor,
    'group' => $group,
    'department' => $department,
    'division' => $division,
    'contract_date' => $contract_date,
    'end_date' => $end_date,
    'file' => '(file_path if uploaded)'
  ];
  print_r($vals);
} else {
  echo "Hardware (issued_records) update values that would be executed:\n";
  $vals = [
    'status' => $status,
    'assignee_name' => $assignee_norm,
    'group_name' => $group,
    'date_issued' => $date_issued,
    'date_borrowed' => $date_borrowed,
    'due_date' => $due_date,
    'employee_id' => $employee_id,
    'branch' => $branch,
    'condition_note' => $condition,
    'file_path' => '(file_path if uploaded)'
  ];
  print_r($vals);
}

// mark todo done
file_put_contents(__DIR__ . '/test_form_sim_output.txt', "assignee_norm=" . $assignee_norm . "\ncat=$cat\nids=" . implode(',', $arr) . "\n");

?>