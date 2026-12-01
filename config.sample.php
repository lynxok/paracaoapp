<?php
/*
 * Copiá este archivo como config.php (en el servidor, NO en GitHub) y completá los datos.
 * Los datos de la base los ves en Hostinger: hPanel → Bases de datos → Administración.
 */

// Base de datos MySQL de Hostinger
const DB_HOST = 'localhost';
const DB_NAME = 'u000000000_paracao';   // nombre de la base
const DB_USER = 'u000000000_tesoreria'; // usuario de la base
const DB_PASS = 'CLAVE_DE_LA_BASE';

// Usuarios administradores (tesorería): usuario => clave inicial.
// Se crean solos si no existen. Después, cambiar la clave acá no modifica la guardada:
// se cambia desde la página (Balance y saldos → Cambiar mi clave).
const ADMINS = [
    'admin'    => 'CLAVE_DEL_ADMIN',
    'Tesorera' => 'CLAVE_DE_TESORERIA',
];

// Usuarios de consulta: usuario = número de lote, clave = número de lote + este sufijo (ej: 12paracao)
const CONSULTA_SUFIJO = 'paracao';

// Zona horaria del barrio
date_default_timezone_set('America/Argentina/Buenos_Aires');
