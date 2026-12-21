<?php
declare(strict_types=1);
$output=[]; $code=0; exec(PHP_BINARY.' public/api/health.php', $output, $code);
$data=json_decode(implode('', $output), true);
if($code!==0 || ($data['status']??null)!=='ok' || ($data['tenant']??null)!=='Demo e.V.') { fwrite(STDERR,"health failed\n"); exit(1); }
echo "health ok\n";
