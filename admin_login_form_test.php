<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/index.php');
if (!is_string($source)) { fwrite(STDERR, "FAIL: source unavailable\n"); exit(1); }
$checks = [
    "name=\"username\"" => 'username field rendered',
    "name=\"password\"" => 'password field rendered',
    "id=\"admin-username\"" => 'username field has a unique id',
    "id=\"admin-password\"" => 'password field has a unique id',
    "pb_admin_username() !== '' && hash_equals(pb_admin_username(), trim((string)(\$_POST['username'] ?? '')))" => 'username checked against ADMIN_USERNAME',
    "pb_admin_password() !== '' && hash_equals(pb_admin_password(), (string)(\$_POST['password'] ?? ''))" => 'password checked against ADMIN_PASSWORD',
    "const APP_BACKEND_VERSION = '4.5.2';" => 'backend version marker',
    "'backend_version' => APP_BACKEND_VERSION" => 'health response exposes backend version',
    'prefers-reduced-motion:reduce' => 'reduced-motion accessibility',
];
$failed=[];
foreach($checks as $needle=>$label) if(strpos($source,$needle)===false) $failed[]=$label;
if(strpos($source,'Sign in to manage payments, API keys and reports.')!==false) $failed[]='obsolete login tagline remains';
if(strpos($source,'Secure server-side session · Firebase Realtime Database')!==false) $failed[]='obsolete login footer remains';
if($failed){fwrite(STDERR,"FAIL: ".implode('; ',$failed)."\n");exit(1);} echo "PASS: username/password form, ENV authentication, version health marker and simplified animated login UI.\n";
