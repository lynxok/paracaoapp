# Altos del Paracao 2 · Sereno

Sistema del barrio para controlar los aportes al sereno. Tiene un plano interactivo de los 195 lotes, registro de pagos por mes, carga de gastos, balance mensual y saldos de cada vecino.

## Usuarios

| Tipo | Usuario | Clave | Qué puede hacer |
|---|---|---|---|
| Administrador | `admin` | la que pongas en `config.php` | Todo, incluida la configuración de correo (Gmail, envío automático, cierre de mes), los registros de envíos, la actividad y cargar respaldos |
| Tesorería | `Tesorera` | la que pongas en `config.php` | Lotes, pagos, gastos, cuota y saldos; enviar recordatorios a los deudores y a un correo puntual. No ve la configuración de correo, los registros ni la actividad |
| Consulta (vecinos) | número de lote, por ejemplo `12` | número + `paracao`, por ejemplo `12paracao` | Ver el plano, quién vive en cada lote, el balance general y **solo su propia cuenta** |

Los vecinos no ven los pagos ni las deudas de los demás lotes; en el balance general ven los totales por mes.

### Roles por lote
El administrador puede darle a cualquier lote el rol **Vecino**, **Tesorería** o **Administrador** (Plano → lote → Editar lote → Rol de este lote). Quien entra con ese número de lote ve la vista de ese rol. Para tesorería o administrador el lote necesita una **clave propia**: la inicial (`número + paracao`) deja de servir. Los usuarios `admin` y `Tesorera` siguen funcionando.

### Cuenta corriente
- **Guardar cuota del mes** (Balance y saldos → Cuota): elegís mes y valor; se carga esa cuota como deuda en la cuenta de cada lote que aporta. Si el mes ya estaba, completa los lotes que falten y actualiza el valor. Se puede anular un mes.
- Cada pago se descuenta de esa cuenta. Saldo = pagos − cuotas.
- **Enviar a los vecinos la deuda a pagar**: manda el recordatorio a todos los que deben y tienen correo.
- **Saldo de inicio del fondo**: se carga una sola vez y se suma al saldo en caja; solo el administrador puede corregirlo.

## Archivos

- `index.html` — la página (plano, pagos, gastos, balance).
- `api.php` — conecta la página con la base de datos MySQL. Crea las tablas sola la primera vez.
- `config.sample.php` — modelo de configuración. **En el servidor** se copia como `config.php` con los datos reales (ese archivo no se sube a GitHub).
- `cron.php` — tarea diaria de Hostinger que manda los recordatorios automáticos (no se puede abrir desde la web).
- `setup.php` — configuración inicial: conecta la base y crea `config.php` (se usa una sola vez).
- `.htaccess` — protege `config.php` y fuerza HTTPS.

Si abrís `index.html` sin servidor (por ejemplo, haciendo doble clic), funciona en **modo de prueba**: guarda los datos solo en ese navegador.

## Instalar en Hostinger

### 1. Crear la base de datos
1. hPanel → **Sitios web** → tu sitio → **Bases de datos** → **Administración**.
2. Creá una base nueva (por ejemplo `paracao`) con un usuario y una clave. Anotá los tres datos: Hostinger les agrega un prefijo, tipo `u123456789_paracao`.

### 2. Subir los archivos desde GitHub
1. hPanel → tu sitio → **Avanzado** → **Git**.
2. **Conectar con GitHub** y dar acceso a este repositorio.
3. Elegí el repositorio `lynxok/paracaoapp`, la rama **`sereno`** y la carpeta de destino (vacía para la raíz del dominio, o por ejemplo `sereno` para `tudominio.com/sereno`).
4. Deploy. Con la conexión de GitHub, cada cambio que se sube al repositorio se publica solo.

### 3. Conectar la base de datos
**Forma fácil:** entrá a `https://tu-dominio/setup.php`, poné el nombre, usuario y clave de la base, y listo: se crea `config.php` solo y la página de configuración se desactiva.

**Forma manual:**
1. hPanel → **Administrador de archivos** → la carpeta donde quedó el sitio.
2. Copiá `config.sample.php` como `config.php` y editá:
   - `DB_NAME`, `DB_USER`, `DB_PASS` con los datos del paso 1.
   - En `ADMINS`, las claves de `admin` y de `Tesorera`.
3. Guardá. Entrá al sitio: la primera vez se crean solas las tablas y los usuarios `admin` y `Tesorera`.

### 4. Ver la base de datos
hPanel → **Bases de datos** → **phpMyAdmin**. Tablas:

- `lotes` — estado (`si` aporta, `no` vive y no aporta, `nd` sin habitar), vecinos y nota de cada lote.
- `pagos` — un registro por mes pagado: lote, mes, fecha de cobro, monto, nota, quién lo cargó.
- `gastos` — fecha, concepto, categoría, monto.
- `config` — cuota mensual y mes de inicio del cobro.
- `usuarios` — usuarios administradores (`admin`, `Tesorera`) con la clave cifrada.

## Recordatorios por correo
- Cada lote tiene un **correo para avisos**: lo carga la tesorería en "Editar lote" o el propio vecino en "Balance y saldos → Tu cuenta".
- **Envío manual:** Balance y saldos → *Recordatorios por correo* → elegís los lotes y "Enviar recordatorio". Solo se avisa a lotes que aportan y deben meses; nunca dos veces el mismo día.
- **Envío automático:** elegí el día del mes. Una tarea diaria de Hostinger (`cron.php`, 10:00) lo manda una vez por mes a los que deben y no recibieron aviso en los últimos 20 días.
- **Cierre de mes:** el último día de cada mes a las 21 h, todos los lotes que aportan y tienen correo reciben un resumen con su cuenta (al día o cuánto deben, mes por mes) y cómo cerró el barrio: ingresos, gastos, resultado, saldo en caja, cuántas casas pagaron y en qué se gastó. También se puede ver un ejemplo y enviarlo a mano.
- Los correos son tarjetas con diseño, **sin links**. Los vecinos que no aportan nunca reciben correos.
- **Aviso de pago:** cuando se registra un pago, el vecino recibe "Recibimos tu pago".
- **Remitente gratis con Gmail:** en *Recordatorios por correo* se carga un Gmail de la tesorería y una "contraseña de aplicación" (Cuenta de Google → Seguridad → Verificación en dos pasos → myaccount.google.com/apppasswords). La contraseña se guarda cifrada y nunca se muestra. Límite de Gmail: 500 correos por día. Sin Gmail, el sistema intenta enviar desde el hosting.
- Todos los envíos quedan en "Últimos envíos", con el motivo si alguno falla.
- Tareas programadas en hPanel → Avanzado → Cron:
  - `0 10 * * *` → `/usr/bin/php /home/u675372216/domains/sereno.lnx.com.ar/public_html/cron.php` (recordatorios)
  - `0 21 * * *` → `/usr/bin/php /home/u675372216/domains/sereno.lnx.com.ar/public_html/cron.php cierre` (cierre de mes; solo envía el último día)

## Pasar datos del modo de prueba a la base
En el modo de prueba, entrá como Tesorera → Plano → **Respaldo** → **Copiar respaldo**. En el sitio de Hostinger, entrá como Tesorera → **Pegar respaldo** → **Cargar respaldo**.

## Seguridad
Protecciones incluidas:
- Claves de administradores guardadas cifradas (bcrypt); `config.php` bloqueado desde la web.
- Bloqueo de 15 minutos tras 8 ingresos fallidos desde la misma conexión.
- Sesión que se cierra sola tras 4 horas sin uso; cookie segura (HttpOnly, Secure, SameSite=Strict).
- Protección contra pedidos de otros sitios (CSRF): solo se aceptan pedidos de la propia página.
- Los vecinos solo leen; todo cambio exige usuario administrador, validado en el servidor.
- Los vecinos no reciben los pagos ni las notas de otros lotes.
- Cada vecino puede cambiar su clave inicial; la tesorería puede restablecerla desde el lote.
- Registro de actividad (Balance y saldos → Actividad): ingresos, fallidos, pagos, borrados, cambios.
- Encabezados de seguridad (HTTPS obligatorio, CSP, anti-iframe) y errores internos ocultos.
- `setup.php` solo acepta bases de esta cuenta de Hostinger y se desactiva después de usarse.

Recomendaciones:
- Mantené este repositorio **privado**.
- Pediles a los vecinos que cambien la clave inicial (`número + paracao`), que es fácil de adivinar.
- Usá claves largas para `admin` y `Tesorera`.
- Hacé un "Copiar respaldo" cada tanto y guardalo fuera del sistema.
