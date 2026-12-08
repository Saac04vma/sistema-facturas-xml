<?php
require_once __DIR__ . '/src/FacturaProcessor.php';

$xsdPath    = __DIR__ . '/schemas/factura.xsd';
$outputDir  = __DIR__ . '/output';
$uploadsDir = __DIR__ . '/output/uploads';

$resultado = null;
$archivoAnalizado = '';
$facturasRegistradas = [];

try {
    $processor = new FacturaProcessor($xsdPath);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!empty($_POST['prueba_preset'])) {
            if ($_POST['prueba_preset'] === 'valida') {
                $archivoAnalizado = __DIR__ . '/data/factura_valida.xml';
                $resultado = $processor->procesar($archivoAnalizado, $outputDir);
            } elseif ($_POST['prueba_preset'] === 'invalida') {
                $archivoAnalizado = __DIR__ . '/data/factura_invalida.xml';
                $resultado = $processor->procesar($archivoAnalizado, $outputDir);
            }
        } elseif (!empty($_FILES['archivo_xml']['tmp_name'])) {
            if (!is_dir($uploadsDir)) {
                mkdir($uploadsDir, 0775, true);
            }
            $nombreLimpio = basename($_FILES['archivo_xml']['name']);
            $destino = $uploadsDir . '/' . time() . '_' . $nombreLimpio;
            if (move_uploaded_file($_FILES['archivo_xml']['tmp_name'], $destino)) {
                $archivoAnalizado = $nombreLimpio;
                $resultado = $processor->procesar($destino, $outputDir);
            } else {
                $resultado = ['exito' => false, 'mensaje' => 'No se pudo guardar el archivo subido.'];
            }
        }
    }

    // Consultar facturas almacenadas en MySQL para mostrar evidencia en pantalla
    $pdo = Database::getConnection();
    $facturasRegistradas = $pdo->query("
        SELECT id, numero_factura, fecha_emision, proveedor_rif, proveedor_nombre, subtotal, impuesto, total
        FROM facturas
        ORDER BY id DESC
    ")->fetchAll();

} catch (Throwable $e) {
    $resultado = ['exito' => false, 'mensaje' => 'Error del sistema: ' . $e->getMessage()];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Gestión de Facturas Electrónicas (XML / XSD)</title>
    <style>
        body { font-family: Arial, sans-serif; max-width: 960px; margin: 30px auto; padding: 0 16px; background: #f5f7fa; color: #222; }
        .card { background: #fff; border-radius: 8px; padding: 20px; margin-bottom: 20px; box-shadow: 0 2px 6px rgba(0,0,0,.08); }
        button { padding: 10px 16px; border: none; border-radius: 6px; cursor: pointer; font-weight: bold; margin-right: 8px; }
        .btn-primary { background: #1d4ed8; color: #fff; }
        .btn-ok { background: #15803d; color: #fff; }
        .btn-err { background: #b91c1c; color: #fff; }
        .alert-ok { background: #dcfce7; border-left: 4px solid #15803d; padding: 12px 16px; border-radius: 4px; }
        .alert-err { background: #fee2e2; border-left: 4px solid #b91c1c; padding: 12px 16px; border-radius: 4px; }
        pre { background: #0f172a; color: #e2e8f0; padding: 14px; border-radius: 6px; overflow-x: auto; font-size: 13px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 14px; }
        th, td { border: 1px solid #cbd5e1; padding: 8px 10px; text-align: left; }
        th { background: #e2e8f0; }
    </style>
</head>
<body>
    <h1>Gestión e Intercambio de Facturas Electrónicas</h1>
    <p>Validación XML/XSD con PHP, almacenamiento en MySQL y exportación a JSON.</p>

    <div class="card">
        <h2>1. Cargar factura XML de proveedor</h2>
        <form method="POST" enctype="multipart/form-data">
            <input type="file" name="archivo_xml" accept=".xml,text/xml" required>
            <button type="submit" class="btn-primary">Validar y Procesar</button>
        </form>
    </div>

    <div class="card">
        <h2>2. Ejecutar pruebas rápidas del proyecto</h2>
        <form method="POST" style="display:inline;">
            <input type="hidden" name="prueba_preset" value="valida">
            <button type="submit" class="btn-ok">Probar factura_valida.xml</button>
        </form>
        <form method="POST" style="display:inline;">
            <input type="hidden" name="prueba_preset" value="invalida">
            <button type="submit" class="btn-err">Probar factura_invalida.xml</button>
        </form>
    </div>

    <?php if ($resultado !== null): ?>
        <div class="card">
            <h2>Resultado de validación y procesamiento</h2>
            <?php if ($archivoAnalizado !== ''): ?>
                <p><strong>Archivo evaluado:</strong> <?= htmlspecialchars(basename($archivoAnalizado)) ?></p>
            <?php endif; ?>

            <div class="<?= !empty($resultado['exito']) ? 'alert-ok' : 'alert-err' ?>">
                <strong><?= htmlspecialchars($resultado['mensaje']) ?></strong>
            </div>

            <?php if (!empty($resultado['errores'])): ?>
                <h3>Detalle de errores XSD:</h3>
                <ul>
                    <?php foreach ($resultado['errores'] as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if (!empty($resultado['archivo_json'])): ?>
                <p><strong>Archivo JSON exportado:</strong> <?= htmlspecialchars($resultado['archivo_json']) ?></p>
            <?php endif; ?>

            <?php if (!empty($resultado['datos_json'])): ?>
                <h3>Transformación a JSON:</h3>
                <pre><?= htmlspecialchars(json_encode($resultado['datos_json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <h2>3. Facturas registradas en MySQL</h2>
        <?php if (empty($facturasRegistradas)): ?>
            <p>Aún no hay facturas válidas registradas en la base de datos.</p>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>N° Factura</th>
                        <th>Fecha</th>
                        <th>RIF Proveedor</th>
                        <th>Proveedor</th>
                        <th>Subtotal</th>
                        <th>IVA</th>
                        <th>Total</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($facturasRegistradas as $f): ?>
                        <tr>
                            <td><?= htmlspecialchars((string)$f['id']) ?></td>
                            <td><?= htmlspecialchars($f['numero_factura']) ?></td>
                            <td><?= htmlspecialchars($f['fecha_emision']) ?></td>
                            <td><?= htmlspecialchars($f['proveedor_rif']) ?></td>
                            <td><?= htmlspecialchars($f['proveedor_nombre']) ?></td>
                            <td><?= number_format((float)$f['subtotal'], 2) ?></td>
                            <td><?= number_format((float)$f['impuesto'], 2) ?></td>
                            <td><strong><?= number_format((float)$f['total'], 2) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</body>
</html>