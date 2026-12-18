# RESPUESTAS · UD9 Mercado del Gremio

## Paso 1 · Conexión PDO

Se ha configurado la conexión con MySQL mediante PDO,
utilizando utf8mb4, excepciones y sentencias preparadas reales.

## Paso 2 · Consultas con filtros

Se ha implementado el catálogo utilizando sentencias preparadas.

Los filtros permiten buscar por tipo, precio máximo y stock.

Para ORDER BY se utiliza una lista blanca de opciones permitidas.

## Paso 3 · Modos de FETCH

### Pregunta 1
Con FETCH_NUM, la primera columna tiene el índice 0.

Por tanto, el temario se equivoca si indica que la primera
columna se obtiene con $row[1].

### Pregunta 2
Para rellenar un select con identificadores y nombres,
utilizaría FETCH_KEY_PAIR.

Este modo devuelve un array donde cada identificador
es una clave y cada nombre es su valor.

## Paso 4 · CRUD

Se han implementado las operaciones:

- Crear objetos.
- Buscar objetos.
- Actualizar objetos.
- Eliminar objetos.

Se utilizan sentencias preparadas para trabajar con seguridad.

## Paso 5 · Inyección SQL

### Login inseguro
La inyección SQL funciona porque el código introduce
directamente los valores escritos por el usuario en la consulta.

Esto permite alterar la condición de autenticación.

### Login seguro
El login seguro utiliza sentencias preparadas.

Además, password_verify() comprueba la contraseña
introducida frente al hash almacenado.

Los datos introducidos no modifican la estructura SQL.

## Paso 6 · Transacciones

### Compra con transacción
Se utiliza beginTransaction() para iniciar la operación.

Si todo funciona, commit() confirma los cambios.

Si ocurre un error, rollBack() deshace los cambios.

### Compra sin transacción
Si ocurre un error después de descontar el oro,
el aventurero puede perderlo sin recibir el objeto.

Esto demuestra la importancia de utilizar transacciones
para mantener la consistencia de la base de datos.

## Paso 7 · Importación CSV

Se utiliza fopen() para abrir el archivo y fgetcsv()
para leer sus líneas.

La importación utiliza una transacción.

El catálogo correcto ha insertado 3 objetos nuevos
y actualizado 2 existentes.

El catálogo incorrecto debe producir un ROLLBACK.

## Capturas

### Paso 1
![Conexión PDO](cap/PASO1.png)

### Paso 2
![Consultas](cap/PASO2.png)

### Paso 4
![CRUD](cap/PASO4.png)

### Paso 5
![Login seguro](cap/PASO5.png)

### Paso 6
![Transacciones](cap/PASO6.png)

### Paso 7 · Importación correcta
![Importación CSV](cap/PASO7.png)

### Paso 7 · Importación incorrecta
![Rollback CSV](cap/PASO7_1.png)

## Uso de IA

He utilizado Microsoft Copilot para recibir ayuda
con la implementación y revisión del código PHP,
la configuración de Docker, la resolución de errores
y la documentación de la actividad.