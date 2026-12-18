# Sistema de Tickets

Aplicación PHP para registrar y administrar tickets, evidencias y módulos administrativos. El repositorio se despliega en Hostinger para `ticket.transportesvaladez.com`.

## Estructura

- `admin/`: panel y módulos administrativos.
- `usuario/`: portal de usuarios.
- `core/`, `shared/`: conexión, autenticación, permisos y componentes compartidos.
- `backend/`: endpoints y librerías existentes.
- `config/`: carga de variables de entorno.
- `css/`, `js/`, `img/`, `fonts/`: recursos de interfaz.
- `uploads/`: archivos dinámicos cargados por usuarios; no versionar su contenido.

## Configuración

### Asistente de instalación

En una copia nueva, abre `instalar.php` desde el navegador. El asistente permite configurar MySQL local o remoto, valida la conexión antes de guardar y genera automáticamente la llave de cifrado. Solo solicita URL base y credenciales de la base principal; correo, Telegram, Gemini y otros conectores se configuran desde el panel cuando se necesiten.

El asistente crea `.env`, pero no crea tablas ni usuarios. Importa el esquema de la base de datos de la aplicación y aplica las migraciones de `sql/migrations/` según corresponda. Después de instalar, elimina `instalar.php` del servidor. No uses el asistente sobre una instalación ya configurada: se bloquea cuando detecta los valores principales en `.env`.

### Resumen diario de tickets por correo

En **Conexiones e integraciones**, configura `REPORTES_DIARIOS_TO` con el correo destinatario. Para varios destinatarios, sepáralos con comas. Configura también el host, usuario y contraseña SMTP de mensajería; si el destinatario del resumen queda vacío, el proceso no enviará correos.

Programa diariamente el script `admin/reportes/enviar_resumen_diario.php` con el PHP de línea de comandos del servidor. Envía los tickets creados durante los siete días completos anteriores (de medianoche a medianoche, hora de Ciudad de México), en formato HTML. Ejemplo de cron en Linux, reemplazando las rutas por las de la instalación:

```cron
0 8 * * * /usr/bin/php /ruta/a/ticket/admin/reportes/enviar_resumen_diario.php
```

En Windows, crea una tarea diaria en el Programador de tareas con `php.exe` como programa y la ruta del script como argumento. El horario de ejecución lo define esa tarea del servidor; el destinatario se cambia desde el panel sin editar el cron.

1. Usa PHP 8.x con `mysqli` y `curl` habilitados, más una base de datos MySQL/MariaDB.
2. Crea `.env` a partir de `.env.example` y configura las credenciales de base de datos y correo que realmente use la instalación.
3. Nunca subas `.env`, contraseñas, tokens ni claves al repositorio. Si una credencial estuvo en un commit compartido, revócala y genera una nueva.
4. Configura la base de datos del sistema. Los respaldos completos con datos reales no se versionan; guarda únicamente migraciones incrementales revisadas en `sql/migrations/`.
5. Asegura que `uploads/` exista, sea escribible por PHP y no permita ejecutar scripts subidos.

### Administración y actividad de buzones

En instalaciones con Buzones, aplica `sql/migrations/20261219_hostinger_administracion.sql` además de las migraciones de responsables, alertas, limpieza y lista blanca. La nueva migración crea seis tablas vacías y se puede volver a ejecutar. No requiere cambiar los cron de limpieza ni de listas.

En **Buzones**, los superadministradores pueden crear una cuenta, asignar un responsable activo, definir departamento, agregar un alias y elegir si recibe alertas de almacenamiento. La limpieza inicia desactivada. Desde **Administrar** pueden modificar perfil y contraseña, gestionar alias o eliminar la cuenta escribiendo su dirección completa. La eliminación afecta a los mensajes del servidor. Los cambios se hacen con `HOSTINGER_API_TOKEN` y están sujetos a permisos y capacidad del plan. Comprueba por separado el acceso del token de Agentic Mail a las cuentas nuevas.

Las contraseñas se generan en el navegador y se envían a Hostinger a través de la aplicación. La aplicación no las guarda. Si un alta se completa parcialmente, abre la cuenta creada y revisa sus datos antes de repetir una operación. **Actividad y rastreo** muestra la auditoría interna, los registros de Hostinger, los motivos de rechazo que entregue el servidor, las cuentas sin responsables activos y los cambios de almacenamiento. El análisis de inactividad consulta siete días de accesos exitosos y depende de la retención del proveedor. La ausencia de registros no prueba que una cuenta esté abandonada.

Para guardar el uso diario y habilitar los avisos, agrega una tarea personalizada cada hora, por ejemplo al minuto 7. Ajusta la ruta a la instalación.

```cron
7 * * * * /usr/bin/php /ruta/ticket/admin/mail/monitorear_buzones.php --telegram
```

Sin `--telegram` solo se captura almacenamiento. Con esa opción se usa el bot y chat de Buzones para enviar un resumen en la primera ejecución de cada semana ISO y alertas con cuenta, IP y cantidad al detectar cinco o más intentos fallidos para el mismo par cuenta/IP durante la hora UTC anterior. Usa un chat restringido al personal autorizado. El resumen incluye las cuentas con cuota disponible, ocupación agregada, buzones al 90 % o más y recuperaciones de los siete días completos previos. El crecimiento semanal requiere una captura de hace siete días.

**Lista negra** mueve mensajes de Entrada a Spam sin borrarlos. Revisa hoy y ayer en UTC para limitar las consultas. La lista blanca prevalece sobre cualquier coincidencia de la negra. Se compara el remitente declarado y quitar una regla no revierte traslados. Las estadísticas cuentan los lotes confirmados después de aplicar esta migración. Las reglas de limpieza existentes siguen aplicando en ambas carpetas.

### Alertas de espacio de buzones

El listado y el CSV muestran el espacio usado, la capacidad y el porcentaje según la última sincronización de Hostinger.

1. Aplica `sql/migrations/20261208_hostinger_buzones_niveles_alerta.sql`. La migración crea la tabla de alertas o actualiza una instalación anterior.
2. En **Conexiones e integraciones → Servicios → Buzones de Hostinger**, guarda el token del bot de alertas y el ID del chat. En un chat privado, inicia la conversación con el bot. En un grupo o canal, agrega el bot y dale permiso para enviar mensajes. Los campos `BUZONES_TELEGRAM_BOT_TOKEN` y `BUZONES_TELEGRAM_CHAT_ID` también se pueden definir en `.env`.
3. Programa `admin/mail/alertar_espacio_buzones.php` con el PHP CLI del servidor. Por ejemplo, para revisar cada 15 minutos en Linux, ajusta las rutas de esta entrada de cron.

```cron
*/15 * * * * /usr/bin/php /ruta/ticket/admin/mail/alertar_espacio_buzones.php
```

En Windows, usa el Programador de tareas con `php.exe` y la ruta del script como argumento.

En **Buzones de Hostinger** puedes elegir el porcentaje de la primera alerta y el incremento en puntos porcentuales. Los valores iniciales son 70 % y 10 puntos, por lo que el bot avisa al llegar al 70 %, 80 %, 90 % y así sucesivamente. También se pueden configurar en `.env` mediante `BUZONES_ALERTA_UMBRAL_PCT` y `BUZONES_ALERTA_INCREMENTO_PCT`.

Si una revisión detecta que el buzón cruzó varios niveles, envía un solo aviso con el nivel más alto alcanzado. Al bajar del primer umbral, se reinicia la secuencia para ese buzón. Las alertas registradas antes de esta actualización se conservan como avisos del 70 %. La detección depende de cuándo Hostinger sincroniza los datos de uso.

### Limpieza manual de buzones

Genera un token en **Hostinger → Agentic Mail → API** con acceso a los buzones que quieres poder limpiar. Guárdalo en **Conexiones e integraciones → Servicios → Buzones de Hostinger** o en `.env` como `HOSTINGER_AGENTIC_MAIL_TOKEN`.

En **Buzones**, pulsa **Limpiar espacio** en el correo elegido. El sistema muestra el total de mensajes anteriores a hoy y los dos días previos, por carpeta. Al confirmar, se eliminan permanentemente los mensajes de la vista previa en todas las carpetas del buzón. Si hubo cambios en los mensajes a eliminar, se solicita una nueva vista previa.

### Limpieza automática de buzones

La limpieza automática empieza desactivada en todos los buzones. Aplica `sql/migrations/20261208_hostinger_limpieza_automatica.sql` y programa una sola tarea del servidor para ejecutar `admin/mail/ejecutar_limpieza_automatica.php` con PHP CLI. Ejemplo de revisión cada 15 minutos en Linux, ajustando las rutas.

```cron
*/15 * * * * /usr/bin/php /ruta/ticket/admin/mail/ejecutar_limpieza_automatica.php
```

Para habilitar **Buzones → Lista blanca global**, aplica también `sql/migrations/20261218_hostinger_lista_blanca.sql`. Programa una tarea independiente cada 5 minutos. Revisa Spam en todos los buzones del dominio accesibles con `HOSTINGER_AGENTIC_MAIL_TOKEN`, aun sin reglas activas. El token necesita permisos para listar carpetas, leer y mover mensajes. Una lista vacía desactiva la revisión de Spam. Si la revisión anterior sigue activa, se omite el nuevo inicio. Los buzones ocupados por la limpieza se revisan en la siguiente pasada.

```cron
*/5 * * * * /usr/bin/php /ruta/ticket/admin/mail/ejecutar_lista_blanca.php
```

El cron inicia un turno cada 5 minutos. Espacia las peticiones de lista blanca un segundo y al alcanzar los 4 minutos termina el buzón en curso. Una vuelta puede requerir varios turnos. Guarda el siguiente buzón y las pausas en `logs/lista-blanca-estado.json`. Ante HTTP 429 detiene el turno y espera al menos un minuto, duplicando la pausa hasta 15 minutos si se repite el límite. Respeta un plazo superior indicado por Hostinger cuando cURL admite Retry-After.

Cada entrada coincide con la dirección From o su dominio exacto, sin distinguir mayúsculas. No se comprueba la autenticidad del remitente. Los mensajes recuperados conservan su antigüedad y siguen sujetos a las reglas de limpieza de Entrada. Quitar una entrada no revierte traslados previos. Los lotes confirmados generan eventos `lista_blanca`.

Las vistas previas, limpiezas manuales y automáticas, cambios de regla y limpiezas IMAP generan eventos JSON en `logs/limpieza-AAAA-MM.log` (UTC). Filtra por `ejecucion` para reunir los eventos de una petición o corrida y por `id` para identificar el buzón de Agentic Mail. Cada lote confirmado indica la cantidad y el acumulado del buzón.

Permite escritura en `logs/` a PHP y al cron. Apache bloquea el acceso web mediante `logs/.htaccess`. En otros servidores bloquea esa ruta antes de publicar. Si falla la escritura se usa el log de errores de PHP. Los archivos incluyen direcciones y nombres de carpetas. Restringe su lectura y elimina los meses que ya no necesites conservar.

En **Buzones → Limpiar espacio → Limpieza automática**, elige el buzón, guarda su regla y activa el interruptor cuando quieras comenzar. Por intervalo, la primera revisión de limpieza vence al transcurrir las horas elegidas desde la activación. Por ocupación, se consulta la cuota de Hostinger y se limpia al alcanzar el porcentaje elegido. Si el buzón sigue sobre ese porcentaje, se vuelve a intentar después de 24 horas. Una revisión que detecta una caída por debajo del porcentaje habilita una nueva limpieza al volver a alcanzarlo.

Aplica también `sql/migrations/20261219_hostinger_dias_conservacion.sql` después de la migración de limpieza automática. Las reglas nuevas y las existentes conservan inicialmente 3 días. Desde **Programar limpieza** puedes elegir de 1 a 3650 días por buzón, contando hoy en hora de Ciudad de México. Cambiar solo los días conserva el calendario de ejecución. Tanto por intervalo como por ocupación, cada ejecución elimina permanentemente los mensajes anteriores al periodo elegido en todas las carpetas. La limpieza manual mantiene su propio corte de 3 días.

### Sincronización de usuarios desde SQL Server

La sincronización de usuarios es exclusivamente manual desde **Conexiones e integraciones**; no hay tarea automática. Permite revisar una vista previa y confirmar dos modos. La vista previa muestra usuario, nombre, correo, estado y acción, pero nunca la contraseña. El modo completo actualiza datos y estado de cuentas existentes y agrega solo usuarios nuevos activos. El modo de nuevos agrega únicamente usuarios activos que no existen en MySQL y omite los existentes. Conserva rol, área y permisos que administra la aplicación. Los usuarios existentes con `status = 'B'` quedan inactivos; los nuevos con `status = 'B'` no se importan. `status = 'A'` queda activo. Una contraseña vacía no se copia ni reemplaza un hash existente.

Antes, aplica `sql/migrations/20261124_usuarios_sincronizacion_sqlserver.sql` y habilita `odbc` y `pdo_odbc` en la configuración PHP del hosting. Ejecuta `odbcinst -j` por SSH y crea `.odbc.ini` en la ruta que aparezca como `USER DATA SOURCES` (en la cuenta actual, `/home/u568802486/.odbc.ini`), con el DSN que usa Hostinger:

```ini
[mssql_odbc]
Description = MSSQL Server
Driver = FreeTDS
Database = ADMP24
Server = 201.165.202.26
Port = 1278
```

Ajusta host y puerto a los valores reales. En `.env`, configura `DB2_HOST`, `DB2_PORT` y `DB2_NAME` con los mismos valores para la prueba TCP, además de `DB2_USER` y `DB2_PASS`. El código conecta con `PDO('odbc:mssql_odbc', ...)`. Usa credenciales SQL con solo permiso de lectura sobre `dbo.Usuarios`.

### Puente HTTPS para tickets en Hostinger Cloud

1. Aplica `sql/migrations/20261207_sqlserver_puente.sql` en la base MySQL de tickets. La sincronización también requiere la migración de usuarios del 24 de noviembre.
2. En **Conexiones e integraciones → Servicios → Puente SQL Server**, guarda un secreto aleatorio de al menos 32 caracteres. También puede configurarse como `SQLSERVER_BRIDGE_SECRET` en el entorno de Hostinger.
3. Copia `scripts/enviar-usuarios-sqlserver.ps1` al servidor Windows `192.168.10.39`. Configura el mismo `SQLSERVER_BRIDGE_SECRET` y `SQLSERVER_BRIDGE_CONNECTION_STRING` en el entorno de la cuenta que ejecutará el script. La cadena debe apuntar a `192.168.10.38,65424` y a la base que contiene `dbo.Usuarios`. Usa una cuenta SQL de solo lectura o autenticación integrada cuando esté disponible. Configura el nombre del servidor y la confianza del certificado según la configuración TLS de SQL Server.
4. Ejecuta el script en ese equipo. En **Conexiones e integraciones → SQL Server**, pulsa **Probar conexión**, genera una vista previa y confirma. Cada envío reemplaza al anterior y vence a las 24 horas. Si llegan datos nuevos entre la vista previa y la confirmación, genera otra vista previa.

El script envía únicamente usuario, nombre, correo y estado mediante HTTPS. Las contraseñas existentes se conservan y las cuentas administrativas se omiten. Después de agregar una cuenta nueva, asígnale una contraseña desde **Usuarios** para que pueda iniciar sesión.

Para programar el envío en Windows, ejecuta `./enviar-usuarios-sqlserver.ps1 -Programar` desde PowerShell en `192.168.10.39`. Indica la base, la cuenta SQL de lectura, el secreto del puente y la contraseña de la cuenta actual de Windows. Se registra la tarea **Tickets - Puente SQL Server** a las 07:00 y 19:00 del servidor, con un primer intento inmediato. Los datos de SQL y el secreto se guardan con el cifrado de credenciales de Windows bajo la cuenta que ejecuta la tarea. Verifica el último envío con **Probar conexión** en tickets. La vista previa y la aplicación de cambios siguen siendo manuales.

La sincronización manual es solo para superadministradores.

La migración `sql/migrations/20261109_usuarios_fecha_creacion.sql` agrega una fecha de creación para las cuentas nuevas y la lista de usuarios. Los registros anteriores quedan sin fecha porque la tabla no conserva el dato histórico.

La migración `sql/migrations/20261118_cotizaciones_destino.sql` agrega a las cotizaciones el puesto o departamento de destino, que también aparece en el PDF y en su nombre de archivo.

La migración `sql/migrations/20261119_licencias_sin_vencimiento.sql` permite clasificar licencias y registrar activos perpetuos o sin fecha de vencimiento.

La migración `sql/migrations/20261120_licencias_detalle_y_claves.sql` agrega modalidad, edición, cantidad, asignación y fecha de compra a las licencias. Aplícala después de la migración del 19 de noviembre. Las claves se cifran con `APP_SETTINGS_ENCRYPTION_KEY`, que debe tener al menos 32 caracteres aleatorios; al abrir Licencias se migran automáticamente las claves históricas en texto plano. La llave debe conservarse para poder descifrar las claves guardadas.

La migración `sql/migrations/20261123_licencias_ciclos_renovacion.sql` agrega frecuencia de renovación e indicador de renovación automática. Aplícala después de las migraciones de licencias del 19 y 20 de noviembre.

## Tickets: asignación, SLA y ayuda

- Antes de desplegar cambios de tickets, aplica una sola vez `sql/migrations/20261007_ticket_operacion_y_base_conocimiento.sql` sobre la base existente.
- La migración conserva los tickets existentes, añade responsables, prioridades, tiempos medibles y las tablas para artículos de ayuda.
- El SLA inicial se mide en minutos corridos (24/7); admin y superadmin pueden ajustar respuesta y resolución desde **Tickets → Políticas SLA**.
- Las políticas actualizadas aplican a tickets nuevos y cuando se cambia la prioridad de un ticket abierto; no reescriben los objetivos ya guardados en tickets existentes.
- La base de conocimiento se administra en el menú Tickets del panel; los artículos publicados aparecen en Centro de ayuda para usuarios.
- Para alertas por correo de respuestas próximas/vencidas y resoluciones próximas/vencidas, aplica `sql/migrations/20261110_alertas_sla.sql`, configura `SLA_ALERTAS_TO` en **Conexiones e integraciones** y programa `admin/tickets/procesar_alertas_sla.php` cada 15 minutos. Una misma alerta por ticket se envía como máximo una vez al día. Requiere SMTP configurado.
- Para configurar el horario de atención de los tickets, aplica una sola vez `sql/migrations/20261112_ticket_horarios_atencion.sql`. Después, admin y superadmin pueden editar el horario base y el de cada responsable en **Tickets → Horarios de atención**. El horario base inicia de lunes a viernes, de 09:00 a 19:00, y se usa mientras el ticket no tenga responsable. El listado, indicadores, reportes y alertas SLA excluyen horas y días inactivos.
- Para normalizar primeras respuestas que quedaron guardadas en UTC mientras el cierre ya estaba en hora de Ciudad de México, aplica una sola vez `sql/migrations/20261113_corregir_primera_respuesta_utc.sql`.
- Ejemplo cron Linux para alertas SLA (ajusta la ruta al PHP y a la instalación):

```cron
*/15 * * * * /usr/bin/php /ruta/a/ticket/admin/tickets/procesar_alertas_sla.php
```

- En Windows, crea una tarea en el Programador de tareas que ejecute `php.exe` con el script anterior como argumento y repítela cada 15 minutos.
- No publiques ni agregues al repositorio el volcado completo de la base: contiene información personal y hashes de contraseñas.

## Despliegue en Hostinger

El repositorio GitHub se despliega en `public_html/ticket` desde la rama `main`. El flujo es:

1. Editar y revisar cambios localmente.
2. Crear un commit y subirlo a GitHub (`Push origin`).
3. Redistribuir desde hPanel, o usar despliegue automático si está activado.
4. Verificar el sitio y los registros de despliegue.

No vacíes manualmente la carpeta del subdominio para publicar. Mantén la configuración `.env` del servidor fuera de Git y conserva los archivos existentes de `uploads/` durante los despliegues.

## Seguridad operativa

- Usa consultas preparadas cuando los valores de una consulta provengan de una solicitud o sesión.
- Protege cada endpoint en el servidor con autenticación, autorización por rol/módulo y token CSRF en acciones que modifican datos.
- Valida tipo, tamaño y nombre de cada archivo cargado; genera nombres aleatorios y almacena los archivos sin permiso de ejecución.
- Evita imprimir datos de solicitudes, errores de base de datos o credenciales en respuestas visibles; registra errores en logs protegidos.
