# Altos del Paracao · Sereno

Sistema del barrio para controlar los aportes al sereno. Tiene un plano interactivo de los 195 lotes, registro de pagos por mes, carga de gastos, balance mensual y saldos de cada vecino.

## Usuarios

| Tipo | Usuario | Clave | Qué puede hacer |
|---|---|---|---|
| Administrador | `admin` | la que pongas en `config.php` | Todo: editar lotes, registrar pagos, cargar gastos, ver todos los saldos, respaldos |
| Tesorería (admin) | `Tesorera` | la que pongas en `config.php` | Lo mismo que `admin` |
| Consulta (vecinos) | número de lote, por ejemplo `12` | número + `paracao`, por ejemplo `12paracao` | Ver el plano, quién vive en cada lote, el balance general y **solo su propia cuenta** |

Los vecinos no ven los pagos ni las deudas de los demás lotes; en el balance general ven los totales por mes.

## Archivos

- `index.html` — la página (plano, pagos, gastos, balance).
- `api.php` — conecta la página con la base de datos MySQL. Crea las tablas sola la primera vez.
- `config.sample.php` — modelo de configuración. **En el servidor** se copia como `config.php` con los datos reales (ese archivo no se sube a GitHub).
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
