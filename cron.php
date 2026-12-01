<?php
/*
 * Tareas diarias de Hostinger (solo desde el servidor, nunca desde el navegador):
 *   php cron.php           -> recordatorios automáticos del mes
 *   php cron.php cierre    -> cierre de mes (corre a diario; envía solo el último día del mes)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('SERENO_CRON', true);
require __DIR__ . '/api.php';
