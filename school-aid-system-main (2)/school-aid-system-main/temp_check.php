<?php
$env = parse_ini_file('C:/xampp/htdocs/school-aid-system/.env');
$pdo = new PDO('mysql:host='.$env['DB_HOST'].';port='.$env['DB_PORT'].';dbname='.$env['DB_NAME'].';charset=utf8mb4', $env['DB_USER'], $env['DB_PASS']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$shift = $pdo->query('SELECT * FROM shifts WHERE id = 12 LIMIT 1')->fetch(PDO::FETCH_ASSOC);
print_r($shift);
$userIds = [];
foreach(['leader_id','backpack_id','protocol_id','b_leader_id','b_backpack_id','b_protocol_id'] as $field){ if(!empty($shift[$field])) $userIds[]=(int)$shift[$field]; }
foreach(['medics','b_medics'] as $field){ if(!empty($shift[$field])){ $arr=json_decode($shift[$field], true); if(is_array($arr)) foreach($arr as $id){ $id=(int)$id; if($id>0) $userIds[]=$id; } }}
$userIds=array_values(array_unique($userIds));
 echo 'userIds: ' . implode(',', $userIds) . "\n";
if(count($userIds)>0){
    $placeholders=implode(',', array_fill(0, count($userIds), '?'));
    $stmt=$pdo->prepare('SELECT user_id,device_token FROM mobile_device_tokens WHERE user_id IN ('.$placeholders.')');
    $stmt->execute($userIds);
    foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row){ echo $row['user_id'] . ' -> ' . $row['device_token'] . "\n"; }
}
