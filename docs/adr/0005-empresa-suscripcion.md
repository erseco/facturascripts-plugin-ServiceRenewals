# ADR-0005 · Empresa de la suscripción

## Decisión del 18 de diciembre de 2026

Se añade la relación nativa `CompanyRelationTrait` y una clave foránea
`idempresa` a la suscripción. Los ciclos apuntan a su suscripción y las
notificaciones a su ciclo. No se repite el titular en esos registros.
Las relaciones se declaran en `multicompany.json` v1. El panel calcula
sus propios totales y filtra sus consultas cuando MultiCompany está activo.

## Motivo

La suscripción anterior carecía de empresa y almacén. El producto y el
cliente pueden utilizarse en varias empresas. En una instalación de prueba
con dos empresas, el generador tomó el almacén predeterminado de la primera
para un servicio de la segunda. Inferir la empresa de un presupuesto antiguo
podría perpetuar el error.

## Consecuencias

La columna admite nulos durante la migración. Con una sola empresa basta
una actualización de las filas sin titular. Con varias decide un administrador.
La acción exige permiso de edición, POST y token del formulario y solo afecta
a una fila que siga sin titular. Al guardar una suscripción nueva o editar una
existente se exige una empresa válida y se rechaza el cambio de titular.

El cron utiliza el almacén activo de la empresa indicado por el documento o
el primero disponible de esa empresa, en el orden de FacturaScripts. La fecha
y el ejercicio se obtienen mediante `setDate()`. No se cambian los valores
globales del usuario. Ante una forma de pago ambigua, el ciclo informa del
fallo. La transacción conserva juntos el documento y su enlace. Los avisos y
las renovaciones descartan los documentos de otra empresa. La configuración
SMTP y los perfiles se mantienen compartidos.
