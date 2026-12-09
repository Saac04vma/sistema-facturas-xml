<?php

require_once __DIR__ . '/../src/FacturaProcessor.php';

$rootDir        = dirname(__DIR__);
$xsdPath        = $rootDir . '/schemas/factura.xsd';
$jsonSchemaPath = $rootDir . '/schemas/factura.schema.json';
$outputDir      = $rootDir . '/output';

$pdo = Database::getConnection();

// Limpiar registros previos de las facturas de prueba para ejecución idempotente
$numerosPrueba = ['FAC-2026-0001', 'FAC-2026-0052', 'FAC-2026-LIM-01'];
$placeholders = implode(',', array_fill(0, count($numerosPrueba), '?'));
$stmtDel = $pdo->prepare("DELETE FROM facturas WHERE numero_factura IN ($placeholders)");
$stmtDel->execute($numerosPrueba);

$processor = new FacturaProcessor($xsdPath, $jsonSchemaPath, $pdo);

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $nombrePrueba, string $detalle = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] $nombrePrueba" . ($detalle !== '' ? " -> $detalle" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] $nombrePrueba" . ($detalle !== '' ? " -> $detalle" : '') . PHP_EOL;
    }
}

// 1. Caso válido estándar
$resValida = $processor->procesar($rootDir . '/data/factura_valida.xml', $outputDir);
assertTrue(
    $resValida['exito'] === true && is_file($resValida['archivo_json'] ?? ''),
    '1. Caso válido (factura_valida.xml)',
    $resValida['mensaje'] ?? ''
);

// 2. Caso válido con firma electrónica y campo opcional omitido en un ítem
$resFirmada = $processor->procesar($rootDir . '/data/factura_valida_firmada.xml', $outputDir);
assertTrue(
    $resFirmada['exito'] === true
        && ($resFirmada['datos_json']['firma_electronica']['algoritmo'] ?? null) === 'RSA-SHA256'
        && array_key_exists('descripcion', $resFirmada['datos_json']['operaciones'][1])
        && $resFirmada['datos_json']['operaciones'][1]['descripcion'] === null,
    '2. Caso válido con firma electrónica y campo opcional nulo',
    $resFirmada['mensaje'] ?? ''
);

// 3. Caso límite (valores mínimos: 1 operación, 0.01, descuento 0, IVA 0%, moneda EUR, sin opcionales)
$resLimite = $processor->procesar($rootDir . '/data/factura_limite.xml', $outputDir);
assertTrue(
    $resLimite['exito'] === true
        && ($resLimite['datos_json']['moneda'] ?? '') === 'EUR'
        && (float)($resLimite['datos_json']['totales']['total'] ?? 0) === 0.01
        && array_key_exists('descripcion', $resLimite['datos_json']['proveedor'])
        && $resLimite['datos_json']['proveedor']['descripcion'] === null
        && array_key_exists('firma_electronica', $resLimite['datos_json'])
        && $resLimite['datos_json']['firma_electronica'] === null,
    '3. Caso límite mínimo (factura_limite.xml)',
    $resLimite['mensaje'] ?? ''
);

// 4. Caso inválido por XSD
$resInvalida = $processor->procesar($rootDir . '/data/factura_invalida.xml', $outputDir);
assertTrue(
    $resInvalida['exito'] === false && !empty($resInvalida['errores']),
    '4. Caso inválido XSD (factura_invalida.xml)',
    $resInvalida['mensaje'] ?? ''
);

// 5. Caso inválido por consistencia aritmética (pasa XSD pero falla validación de negocio)
$resInconsistente = $processor->procesar($rootDir . '/data/factura_inconsistente.xml', $outputDir);
assertTrue(
    $resInconsistente['exito'] === false && count($resInconsistente['errores'] ?? []) >= 2,
    '5. Caso inválido aritmético (factura_inconsistente.xml)',
    $resInconsistente['mensaje'] ?? ''
);

// 6. Caso de seguridad XXE / DOCTYPE
$resXxe = $processor->procesar($rootDir . '/data/factura_xxe_invalida.xml', $outputDir);
assertTrue(
    $resXxe['exito'] === false && str_contains($resXxe['mensaje'] ?? '', 'seguridad'),
    '6. Bloqueo de ataque XML externo / XXE (factura_xxe_invalida.xml)',
    $resXxe['mensaje'] ?? ''
);

// 7. Caso de factura duplicada
$resDuplicada = $processor->procesar($rootDir . '/data/factura_valida.xml', $outputDir);
assertTrue(
    $resDuplicada['exito'] === false && str_contains($resDuplicada['mensaje'] ?? '', 'ya se encuentra registrada'),
    '7. Control de factura duplicada',
    $resDuplicada['mensaje'] ?? ''
);

// 8. Validación JSON Schema (caso válido e inválido)
$jsonValidoCheck = $processor->validarJsonExterno((string)file_get_contents($rootDir . '/data/json_valido.json'));
assertTrue(
    $jsonValidoCheck['valido'] === true,
    '8a. Validación JSON Schema (json_valido.json)'
);

$jsonInvalidoCheck = $processor->validarJsonExterno((string)file_get_contents($rootDir . '/data/json_invalido.json'));
assertTrue(
    $jsonInvalidoCheck['valido'] === false && count($jsonInvalidoCheck['errores']) >= 5,
    '8b. Validación JSON Schema (json_invalido.json)',
    count($jsonInvalidoCheck['errores']) . ' errores detectados'
);

// 9. Consultas en MySQL (Relacionales + Semiestructuradas JSON)
$todas = $processor->listarFacturas();
assertTrue(count($todas) >= 3, '9a. Consulta listarFacturas()', count($todas) . ' registros');

$soloEur = $processor->listarFacturas('EUR');
assertTrue(
    count($soloEur) === 1 && $soloEur[0]['numero_factura'] === 'FAC-2026-LIM-01',
    '9b. Consulta filtrada por moneda EUR'
);

$soloFirmadas = $processor->listarFacturas(null, true);
assertTrue(
    count($soloFirmadas) >= 1 && $soloFirmadas[0]['numero_factura'] === 'FAC-2026-0052',
    '9c. Consulta semiestructurada JSON (tiene_firma = true)'
);

$porCodigoJson = $processor->listarFacturas(null, null, 'ELEC-101');
assertTrue(
    count($porCodigoJson) >= 1 && $porCodigoJson[0]['numero_factura'] === 'FAC-2026-0001',
    '9d. Consulta semiestructurada JSON_CONTAINS (ELEC-101)'
);

$detalle = $processor->obtenerDetalleFactura((int)$resValida['factura_id']);
assertTrue(
    $detalle !== null
        && (float)$detalle['factura']['descuento'] === 50.00
        && count($detalle['detalles']) === 2,
    '9e. Consulta JOIN obtenerDetalleFactura() con descuento persistido'
);

$resumen = $processor->resumenPorProveedor();
assertTrue(count($resumen) >= 3, '9f. Consulta agregada resumenPorProveedor()');

$metaJson = $processor->buscarPorMetadataJson('RSA-SHA256', 'soporte');
assertTrue(
    count($metaJson) >= 1 && $metaJson[0]['numero_factura'] === 'FAC-2026-0052',
    '9g. Consulta semiestructurada buscarPorMetadataJson()'
);

// 10. Transformación inversa MySQL/JSON -> XML válido contra XSD
$xmlReconstruido = $processor->exportarFacturaXml((int)$resFirmada['factura_id']);
$domCheck = new DOMDocument();
$xmlValido = $xmlReconstruido !== null && $domCheck->loadXML($xmlReconstruido) && $domCheck->schemaValidate($xsdPath);
assertTrue($xmlValido, '10. Transformación MySQL/JSON -> XML válido contra XSD');

echo PHP_EOL . "Resumen: $passed pasaron, $failed fallaron." . PHP_EOL;
exit($failed > 0 ? 1 : 0);
