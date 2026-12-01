<?php
/*
 * Tarea diaria de Hostinger: envía los recordatorios automáticos del mes.
 * Solo se ejecuta desde el servidor (línea de comandos), nunca desde el navegador.
 * Comando: php /home/USUARIO/domains/DOMINIO/public_html/cron.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('SERENO_CRON', true);
require __DIR__ . '/api.php';
