<?php
require_once __DIR__ . '/../config/database.php';

class FacturaProcessor {
    private string $xsdPath;
    private PDO $pdo;

    public function __construct(string $xsdPath) {
        $this->xsdPath = $xsdPath;
        $this->pdo = Database::getConnection();
    }

    public function procesar(string $xmlPath, string $outputJsonDir): array {
        if (!file_exists($xmlPath)) {
            return ['exito' => false, 'mensaje' => "Archivo XML no encontrado: $xmlPath"];
        }

        // 1. Validación XML contra XSD
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->load($xmlPath);

        if (!$dom->schemaValidate($this->xsdPath)) {
            $errores = $this->obtenerErroresLibxml();
            libxml_clear_errors();
            return [
                'exito'   => false,
                'mensaje' => 'Documento RECHAZADO: No cumple con el esquema XSD.',
                'errores' => $errores
            ];
        }
        libxml_clear_errors();

        // 2. Parseo con SimpleXML
        $xml = simplexml_load_file($xmlPath);
        $numFactura    = (string)$xml->metadatos->numeroDeFactura;
        $fechaEmision  = (string)$xml->metadatos->fechaDeEmision;
        $moneda        = (string)$xml->metadatos->moneda;
        $rifProveedor  = (string)$xml->proveedor->rif;
        $nombreProv    = (string)$xml->proveedor->nombre;
        $ubicacionProv = (string)$xml->proveedor->ubicacion;
        $rifReceptor   = (string)$xml->receptor->rif;
        $nombreRecep   = (string)$xml->receptor->nombre;
        $ubicacionRecep = (string)$xml->receptor->ubicacion;

        // 3. Persistencia en MySQL con Transacción
        try {
            $this->pdo->beginTransaction();

            $stmt = $this->pdo->prepare("
                INSERT INTO facturas (numero_factura, fecha_emision, proveedor_rif, proveedor_nombre, proveedor_ubicacion, 
                receptor_rif, receptor_nombre, receptor_ubicacion, subtotal, impuesto, total)

                VALUES (:num, :fecha, :rif, :nombre, :ubic, :rec_rif, :rec_nombre, :rec_ubic, :sub, :imp, :tot)
            ");
            $stmt->execute([
                ':num'         => $numFactura,
                ':fecha'       => $fechaEmision,
                ':rif'         => $rifProveedor,
                ':nombre'      => $nombreProv,
                ':ubic'        => $ubicacionProv,
                ':rec_rif'     => $rifReceptor,
                ':rec_nombre'  => $nombreRecep,
                ':rec_ubic'    => $ubicacionRecep,
                ':sub'    => (float)$xml->totales->subtotal,
                ':imp'    => (float)$xml->totales->iva,
                ':tot'    => (float)$xml->totales->total
            ]);

            $facturaId = (int)$this->pdo->lastInsertId();

            $stmtDetalle = $this->pdo->prepare("
                INSERT INTO factura_detalles (factura_id, codigo_producto, descripcion, cantidad, precio_unitario, total_linea)
                VALUES (:fid, :cod, :desc, :cant, :precio, :tot)
            ");

            $itemsArray = [];
            foreach ($xml->operaciones->operacion as $op) {
                $codigo       = (string)$op->codigo;
                $nombreProd   = (string)$op->nombreProducto;
                $descExtra    = trim((string)$op->descripcion);
                $descripcion  = $descExtra !== '' ? "$nombreProd ($descExtra)" : $nombreProd;
                $cantidad     = (int)$op->cantidad;
                $precioUnidad = (float)$op->precioUnidad;
                $totalLinea   = (float)$op->totalLinea;

                $stmtDetalle->execute([
                    ':fid'    => $facturaId,
                    ':cod'    => $codigo,
                    ':desc'   => $descripcion,
                    ':cant'   => $cantidad,
                    ':precio' => $precioUnidad,
                    ':tot'    => $totalLinea
                ]);

                $itemsArray[] = [
                    'codigo'          => $codigo,
                    'nombre_producto' => $nombreProd,
                    'descripcion'     => $descExtra,
                    'cantidad'        => $cantidad,
                    'precio_unitario' => $precioUnidad,
                    'total_linea'     => $totalLinea
                ];
            }

            $this->pdo->commit();

            // 4. Transformación / Exportación a JSON
            $estructuraJson = [
                'id_interno'     => $facturaId,
                'numero_factura' => $numFactura,
                'fecha_emision'  => $fechaEmision,
                'moneda'         => $moneda,
                'proveedor'      => [
                    'rif'       => $rifProveedor,
                    'nombre'    => $nombreProv,
                    'ubicacion' => (string)$xml->proveedor->ubicacion
                ],
                'receptor'       => [
                    'rif'       => $rifReceptor,
                    'nombre'    => $nombreRecep,
                    'ubicacion' => (string)$xml->receptor->ubicacion
                ],
                'operaciones'    => $itemsArray,
                'totales'        => [
                    'subtotal'       => (float)$xml->totales->subtotal,
                    'descuento'      => (float)$xml->totales->descuento,
                    'iva_porcentaje' => (float)$xml->totales->ivaPorcentaje,
                    'iva'            => (float)$xml->totales->iva,
                    'total'          => (float)$xml->totales->total
                ],
                'exportado_en'   => date('c')
            ];

            if (!is_dir($outputJsonDir)) {
                mkdir($outputJsonDir, 0775, true);
            }

            $jsonFilePath = rtrim($outputJsonDir, '/') . '/' . $numFactura . '.json';
            file_put_contents($jsonFilePath, json_encode($estructuraJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return [
                'exito'        => true,
                'mensaje'      => "Factura $numFactura validada, registrada en MySQL y exportada a JSON.",
                'archivo_json' => $jsonFilePath,
                'datos_json'   => $estructuraJson
            ];

        } catch (PDOException $e) {
            $this->pdo->rollBack();
            return [
                'exito'   => false,
                'mensaje' => 'Error de base de datos: ' . $e->getMessage()
            ];
        }
    }

    private function obtenerErroresLibxml(): array {
        $errores = [];
        foreach (libxml_get_errors() as $error) {
            $errores[] = sprintf("Línea %d: %s", $error->line, trim($error->message));
        }
        return $errores;
    }
}