# Módulo de Plantas Destino (Clientes)

Este módulo gestiona la creación, edición y activación/inactivación de las plantas destino (clientes), así como sus puntos de llegada registrados en `punto_guia`.

## Estructura del Módulo

- **Endpoints (`PlantasDestinoEndpoints.php`):** Define los endpoints de la API bajo el prefijo `plantas-destino`.
- **Controller (`Controllers/PlantasDestinoController.php`):** Valida las peticiones y responde en formato JSON.
- **Service (`Services/PlantasDestinoService.php`):** Contiene las reglas del negocio de las plantas destino y sus puntos de llegada.
- **Data (`Data/PlantasDestinoData.php`):** Concentra las consultas SQL nativas y operaciones a la base de datos.

## Endpoints

Todas las rutas requieren autenticación con token JWT (`auth.jwt.custom`):

- `GET /api/plantas-destino` - Listar todas las plantas destino con contadores de cuentas y puntos de llegada activos.
- `POST /api/plantas-destino` - Registrar una nueva planta de destino.
- `PUT /api/plantas-destino/{id}` - Editar los datos de una planta.
- `GET /api/plantas-destino/{id}` - Obtener el detalle de una planta.
- `PATCH /api/plantas-destino/{id}/estado` - Cambiar el estado (Activo/Inactivo) de una planta de destino.
- `GET /api/plantas-destino/{id}/puntos-llegada` - Listar los puntos de llegada del cliente.
- `POST /api/plantas-destino/puntos-llegada` - Registrar un punto de llegada (`punto_guia` con `id_cliente` y `tipo = 'Llegada'`).
- `PUT /api/plantas-destino/puntos-llegada/{id}` - Editar un punto de llegada.
- `PATCH /api/plantas-destino/puntos-llegada/{id}/estado` - Cambiar el estado (Activo/Inactivo) de un punto de llegada.
