<?php
declare(strict_types=1);

/**
 * Operaciones del mercado que tocan varias tablas a la vez:
 * compras (transacción), estadísticas e importación/exportación CSV.
 */
final class MercadoModelo
{
    /** Pasos ejecutados en la última compra, para enseñarlos en pantalla. */
    public array $traza = [];

    public function __construct(private PDO $pdo) {}

    /**
     * Un aventurero compra $cantidad unidades de un objeto.
     *
     * Son CUATRO escrituras que tienen que ocurrir todas o ninguna:
     * 1. restar el oro al aventurero
     * 2. restar el stock al objeto
     * 3. meter el objeto en su zurrón
     * 4. registrar la compra
     *
     * @param bool $conTransaccion false = versión SIN transacción
     * @param bool $forzarFallo true = simula un fallo después de cobrar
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

            // 1. Iniciar la transacción
            if ($conTransaccion) {
                $this->pdo->beginTransaction();
                $this->traza[] = 'Transacción iniciada.';
            } else {
                $this->traza[] = 'Compra SIN transacción.';
            }

            // 2. Consultar el oro del aventurero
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

            // 3. Consultar el precio y el stock del objeto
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

            // 4. Comprobar stock suficiente
            if ($stock < $cantidad) {
                throw new DomainException(
                    'No hay stock suficiente para realizar la compra.'
                );
            }

            // 5. Comprobar oro suficiente
            if ($oro < $total) {
                throw new DomainException(
                    'El aventurero no tiene oro suficiente.'
                );
            }

            $this->traza[] = 'Comprobaciones de oro y stock superadas.';

            // 6. Restar oro al aventurero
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

            // 7. Simular un fallo después de cobrar
            if ($forzarFallo) {
                $this->traza[] = 'Se ha producido un fallo simulado.';

                throw new RuntimeException(
                    'Fallo simulado tras cobrar'
                );
            }

            // 8. Restar stock del objeto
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

            // 9. Añadir el objeto al zurrón del aventurero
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

            // 10. Registrar la compra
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

            // 11. Confirmar la transacción
            if ($conTransaccion) {
                $this->pdo->commit();

                $this->traza[] = 'COMMIT realizado. Compra confirmada.';
            } else {
                $this->traza[] = 'Compra realizada sin transacción.';
            }

        } catch (Throwable $ex) {

            // Deshacer los cambios si existe una transacción activa
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();

                $this->traza[] = 'ROLLBACK realizado. Cambios deshechos.';
            } else {
                $this->traza[] = 'No hay transacción activa para deshacer cambios.';
            }

            $this->traza[] = 'Error: ' . $ex->getMessage();

            // Relanzar la excepción
            throw $ex;
        }
    }

    /**
     * Oro gastado por cada aventurero.
     * LEFT JOIN para incluir a quien no ha comprado.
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
     * Cabecera esperada:
     * nombre;tipo;rareza;precio;stock;descripcion
     *
     * Este método corresponde al Paso 7.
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

        // TODO 7.1 · Abrir el fichero con fopen().

        // TODO 7.2 · Leer y validar la cabecera.

        // TODO 7.3 · Preparar INSERT ... ON DUPLICATE KEY UPDATE.

        // TODO 7.4 · Recorrer y validar las líneas del CSV.

        // TODO 7.5 · Confirmar o deshacer la transacción.

        throw new Pendiente(
            'Paso 7: completa MercadoModelo::importarCsv()'
        );
    }
}