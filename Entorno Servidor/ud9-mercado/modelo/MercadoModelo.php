<?php
declare(strict_types=1);

/**
 * Operaciones del mercado que tocan varias tablas a la vez:
 * compras (transacción), estadísticas e importación/exportación CSV.
 */
final class MercadoModelo
{
    /** Pasos ejecutados en la última compra. */
    public array $traza = [];

    public function __construct(private PDO $pdo) {}

    /**
     * Un aventurero compra una cantidad de unidades de un objeto.
     *
     * @throws DomainException si no hay oro o stock suficiente
     * @throws PDOException si falla la base de datos
     */
    public function comprar(
        int $aventureroId,
        int $objetoId,
        int $cantidad,
        bool $conTransaccion = true,
        bool $forzarFallo = false
    ): void {
        $this->traza = [];

        if ($cantidad < 1) {
            throw new DomainException('La cantidad debe ser al menos 1.');
        }

        try {
            if ($conTransaccion) {
                $this->pdo->beginTransaction();
                $this->traza[] = 'Transacción iniciada.';
            } else {
                $this->traza[] = 'Compra SIN transacción.';
            }

            // Consultar el oro del aventurero
            $sqlAventurero = 'SELECT oro FROM aventureros WHERE id = ?';

            if ($conTransaccion) {
                $sqlAventurero .= ' FOR UPDATE';
            }

            $stmt = $this->pdo->prepare($sqlAventurero);
            $stmt->execute([$aventureroId]);

            $aventurero = $stmt->fetch();

            if (!$aventurero) {
                throw new DomainException('El aventurero no existe.');
            }

            $oro = (int) $aventurero['oro'];

            $this->traza[] = "Oro disponible: $oro.";

            // Consultar precio y stock
            $sqlObjeto = 'SELECT precio, stock FROM objetos WHERE id = ?';

            if ($conTransaccion) {
                $sqlObjeto .= ' FOR UPDATE';
            }

            $stmt = $this->pdo->prepare($sqlObjeto);
            $stmt->execute([$objetoId]);

            $objeto = $stmt->fetch();

            if (!$objeto) {
                throw new DomainException('El objeto no existe.');
            }

            $precio = (int) $objeto['precio'];
            $stock = (int) $objeto['stock'];

            $total = $precio * $cantidad;

            $this->traza[] = "Precio unitario: $precio.";
            $this->traza[] = "Stock disponible: $stock.";
            $this->traza[] = "Coste total: $total.";

            // Comprobar stock
            if ($stock < $cantidad) {
                throw new DomainException(
                    'No hay stock suficiente para realizar la compra.'
                );
            }

            // Comprobar oro
            if ($oro < $total) {
                throw new DomainException(
                    'El aventurero no tiene oro suficiente.'
                );
            }

            $this->traza[] = 'Comprobaciones de oro y stock superadas.';

            // Restar oro
            $stmt = $this->pdo->prepare(
                'UPDATE aventureros
                 SET oro = oro - :total
                 WHERE id = :id'
            );

            $stmt->execute([
                ':total' => $total,
                ':id' => $aventureroId
            ]);

            $this->traza[] = "Se han descontado $total de oro.";

            // Simular fallo
            if ($forzarFallo) {
                $this->traza[] = 'Se ha producido un fallo simulado.';

                throw new RuntimeException(
                    'Fallo simulado tras cobrar'
                );
            }

            // Restar stock
            $stmt = $this->pdo->prepare(
                'UPDATE objetos
                 SET stock = stock - :cantidad
                 WHERE id = :id'
            );

            $stmt->execute([
                ':cantidad' => $cantidad,
                ':id' => $objetoId
            ]);

            $this->traza[] = "Se han descontado $cantidad unidades del stock.";

            // Añadir al zurrón
            $stmt = $this->pdo->prepare(
                'INSERT INTO zurron
                    (aventurero_id, objeto_id, cantidad)
                 VALUES
                    (:aventurero, :objeto, :cantidad) AS nuevo
                 ON DUPLICATE KEY UPDATE
                    cantidad = zurron.cantidad + nuevo.cantidad'
            );

            $stmt->execute([
                ':aventurero' => $aventureroId,
                ':objeto' => $objetoId,
                ':cantidad' => $cantidad
            ]);

            $this->traza[] = 'Objeto añadido o actualizado en el zurrón.';

            // Registrar compra
            $stmt = $this->pdo->prepare(
                'INSERT INTO compras
                    (aventurero_id, objeto_id, cantidad, precio_unitario)
                 VALUES
                    (:aventurero, :objeto, :cantidad, :precio)'
            );

            $stmt->execute([
                ':aventurero' => $aventureroId,
                ':objeto' => $objetoId,
                ':cantidad' => $cantidad,
                ':precio' => $precio
            ]);

            $this->traza[] = 'Compra registrada correctamente.';

            if ($conTransaccion) {
                $this->pdo->commit();
                $this->traza[] = 'COMMIT realizado. Compra confirmada.';
            } else {
                $this->traza[] = 'Compra realizada sin transacción.';
            }

        } catch (Throwable $ex) {

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
                $this->traza[] = 'ROLLBACK realizado. Cambios deshechos.';
            } else {
                $this->traza[] = 'No hay transacción activa para deshacer cambios.';
            }

            $this->traza[] = 'Error: ' . $ex->getMessage();

            throw $ex;
        }
    }

    /**
     * Oro gastado por cada aventurero.
     */
    public function oroGastadoPorAventurero(): array
    {
        return $this->pdo->query(
            'SELECT a.nombre,
                    COALESCE(SUM(c.cantidad * c.precio_unitario), 0) AS gastado
             FROM aventureros a
             LEFT JOIN compras c ON c.aventurero_id = a.id
             WHERE a.usuario <> \'admin\'
             GROUP BY a.id, a.nombre
             ORDER BY gastado DESC'
        )->fetchAll();
    }

    /**
     * Últimas compras registradas.
     */
    public function ultimasCompras(int $limite = 10): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id,
                    c.fecha,
                    a.nombre AS aventurero,
                    o.nombre AS objeto,
                    c.cantidad,
                    c.precio_unitario,
                    c.cantidad * c.precio_unitario AS total
             FROM compras c
             JOIN aventureros a ON a.id = c.aventurero_id
             JOIN objetos o ON o.id = c.objeto_id
             ORDER BY c.fecha DESC, c.id DESC
             LIMIT :limite'
        );

        $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * Importa o actualiza objetos desde un CSV separado por ';'.
     *
     * Cabecera:
     * nombre;tipo;rareza;precio;stock;descripcion
     *
     * Si alguna línea es incorrecta, se deshacen todos los cambios.
     *
     * @return array{insertados:int, actualizados:int, errores:list<string>}
     */
    public function importarCsv(string $ruta): array
    {
        $resultado = [
            'insertados' => 0,
            'actualizados' => 0,
            'errores' => []
        ];

        $esperada = [
            'nombre',
            'tipo',
            'rareza',
            'precio',
            'stock',
            'descripcion'
        ];

        // 7.1 Abrir el fichero para lectura
        $f = @fopen($ruta, 'r');

        if ($f === false) {
            throw new RuntimeException(
                'No se ha podido abrir el fichero CSV.'
            );
        }

        try {

            // 7.2 Leer cabecera
            $cabecera = fgetcsv($f, null, ';', '"', '');

            if ($cabecera === false) {
                throw new DomainException(
                    'El fichero CSV está vacío.'
                );
            }

            // Eliminar BOM UTF-8 de la primera columna
            $cabecera[0] = preg_replace(
                '/^\xEF\xBB\xBF/',
                '',
                $cabecera[0]
            );

            // Comprobar la cabecera
            if ($cabecera !== $esperada) {
                throw new DomainException(
                    'La cabecera del CSV no es correcta.'
                );
            }

            // 7.3 Preparar INSERT con actualización de duplicados
            $sql = '
                INSERT INTO objetos
                    (nombre, tipo, rareza, precio, stock, descripcion)
                VALUES
                    (:nombre, :tipo, :rareza, :precio, :stock, :descripcion) AS nuevo
                ON DUPLICATE KEY UPDATE
                    tipo = nuevo.tipo,
                    rareza = nuevo.rareza,
                    precio = nuevo.precio,
                    stock = nuevo.stock,
                    descripcion = nuevo.descripcion
            ';

            $stmt = $this->pdo->prepare($sql);

            // 7.4 Iniciar transacción
            $this->pdo->beginTransaction();

            $numeroLinea = 1;

            // Recorrer cada línea del CSV
            while (($campos = fgetcsv($f, null, ';', '"', '')) !== false) {

                $numeroLinea++;

                // Ignorar líneas vacías
                if ($campos === [null]) {
                    continue;
                }

                // Comprobar el número de columnas
                if (count($campos) !== count($esperada)) {
                    $resultado['errores'][] =
                        "Línea $numeroLinea: número de columnas incorrecto.";

                    continue;
                }

                // Convertir columnas en array asociativo
                $fila = array_combine($esperada, $campos);

                // Validar datos
                [$datos, $errores] = ObjetoModelo::validar($fila);

                if ($errores) {

                    foreach ($errores as $error) {
                        $resultado['errores'][] =
                            "Línea $numeroLinea: $error";
                    }

                    continue;
                }

                // Ejecutar INSERT o UPDATE
                $stmt->execute([
                    ':nombre' => $datos['nombre'],
                    ':tipo' => $datos['tipo'],
                    ':rareza' => $datos['rareza'],
                    ':precio' => $datos['precio'],
                    ':stock' => $datos['stock'],
                    ':descripcion' => $datos['descripcion'] === ''
                        ? null
                        : $datos['descripcion']
                ]);

                // Contabilizar resultados
                $filas = $stmt->rowCount();

                if ($filas === 1) {
                    $resultado['insertados']++;
                } elseif ($filas === 2) {
                    $resultado['actualizados']++;
                }
            }

            // 7.5 Comprobar errores
            if ($resultado['errores']) {

                $this->pdo->rollBack();

                // Deshacer también los contadores
                $resultado['insertados'] = 0;
                $resultado['actualizados'] = 0;

            } else {

                // Confirmar todos los cambios
                $this->pdo->commit();
            }

            return $resultado;

        } catch (Throwable $ex) {

            // Deshacer cambios si existe una transacción activa
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $ex;

        } finally {

            // Cerrar siempre el fichero
            fclose($f);
        }
    }
}
