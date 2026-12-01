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

// Usuario de la tesorería (administrador). Se crea solo la primera vez que se usa el sistema.
// Después de ese primer ingreso, cambiar estos valores ya no modifica la clave guardada.
const ADMIN_USER = 'Tesorera';
const ADMIN_PASS = 'CAMBIAR_ESTA_CLAVE';

// Usuarios de consulta: usuario = número de lote, clave = número de lote + este sufijo (ej: 12paracao)
const CONSULTA_SUFIJO = 'paracao';

// Zona horaria del barrio
date_default_timezone_set('America/Argentina/Buenos_Aires');
