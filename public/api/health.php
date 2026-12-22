<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['status'=>'ok','app'=>'HogCare','tenant'=>'Demo e.V.'], JSON_UNESCAPED_UNICODE);
