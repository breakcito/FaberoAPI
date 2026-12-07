# Módulo API: Organigrama (Deep Dive)

Gestiona la estructura jerárquica de la organización, definiendo las áreas funcionales y los cargos disponibles para el personal.

## 🛠 Componentes del Módulo

### 1. Controlador (`OrganigramaController`)

- **`crear_area`**:
    - **Validación**: Valida que el nombre del área no sea nulo y sea único.
- **`editar_area`**:
    - **Validación**: Valida que el nombre no sea nulo y que no esté duplicado
      (el área en edición se excluye de la comprobación).
- **`crear_cargo`**:
    - **Validación**: Requiere la vinculación obligatoria a un `id_area` existente.
- **`editar_cargo`**:
    - **Validación**: Requiere `id_area` existente y nombre único **dentro de
      esa área** (el cargo en edición se excluye). Permite mover el cargo a
      otra área.

### 2. Servicio de Estructura Organizativa (`OrganigramaService`)

- **Gestión de Áreas**:
    - **Validación de Unicidad**: Asegura que no existan áreas duplicadas en la raíz de la organización.
- **Gestión de Cargos**:
    - **Contextualización**: Valida que el nombre del cargo sea único **dentro de su misma área**, permitiendo que existan cargos similares en áreas distintas si fuera necesario.
- **Ciclo de Vida de Cargos**:
    - `cambiar_estado_cargo`: Implementa un "Toggle" de estado (Activo/Inactivo), permitiendo inhabilitar cargos obsoletos sin borrarlos de la base de datos, preservando la integridad de los perfiles de empleados históricos.

### 3. Capa de Datos (`AreasData`, `CargosData`)

- **SQL de Integridad**:
    - `verificar_nombre_duplicado`: Consultas rápidas para asegurar la limpieza del catálogo. Admiten excluir el registro en edición (`$except_id`).
- **Persistencia**:
    - Maneja las tablas maestras `area` y `cargo`.

### 4. Endpoints

| Método | Ruta | Qué hace |
|---|---|---|
| `GET` | `/api/organigrama/areas` | Lista las áreas |
| `POST` | `/api/organigrama/areas` | Crea un área |
| `PUT` | `/api/organigrama/areas/{id_area}` | Edita el nombre del área |
| `GET` | `/api/organigrama/cargos/{id_area}` | Lista los cargos de un área |
| `POST` | `/api/organigrama/cargos` | Crea un cargo |
| `PUT` | `/api/organigrama/cargos/{id_cargo}` | Edita el cargo (nombre y área) |
| `PATCH` | `/api/organigrama/cargos/{id_cargo}/estado` | Alterna Activo/Inactivo |

## ⚙️ Reglas de Negocio

- **Jerarquía Rígida**: Todo cargo debe pertenecer a un área. No existen cargos independientes.
- **Preservación Histórica**: La eliminación física de áreas o cargos está restringida si existen empleados vinculados, favoreciendo el uso del cambio de estado.

## 📂 Esquema de Base de Datos Relacionada

- `area`: Departamentos de la empresa (Ej: Logística, Mina, RRHH).
- `cargo`: Puestos de trabajo dentro de las áreas.
- `empleado`: Consumidor final de esta estructura.
