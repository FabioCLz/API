<?php
require __DIR__ . '/vendor/autoload.php';

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;

$app = AppFactory::create();


$app->add(function ($req, $handler) {
    $response = $handler->handle($req);
    return $response
        ->withHeader('Access-Control-Allow-Origin', '*')
        ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization')
        ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS');
});


$app->options('/{routes:.+}', function ($request, $response, $args) {
    return $response;
});

function getDB() {
    $host = 'localhost';
    $db = 'impuestos';
    $user = 'root';
    $pass = '';
    $dsn = "mysql:host=$host;dbname=$db;charset=utf8mb4";
    try {
        $pdo = new PDO($dsn, $user, $pass);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    } catch(PDOException $e) {
        die("Error de conexión: " . $e->getMessage());
    }
}

// registrar transacción
$app->post('/transaccion', function(Request $request, Response $response) {
    $body = $request->getBody()->getContents();
    $data = json_decode($body, true);

    if(!isset($data['codigo'], $data['codoperacion'], $data['fecha'], $data['montototal'], $data['detalle'])) {
        $response->getBody()->write(json_encode([
            'error' => 'JSON incompleto',
            'detalle' => 'Faltan campos obligatorios (codigo, codoperacion, fecha, montototal, detalle)'
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
    }

    $codigo = (int)$data['codigo'];
    $codoperacion = (int)$data['codoperacion'];
    $fecha = $data['fecha'];
    $montototal = (float)$data['montototal'];
    $detalle = $data['detalle'];

    if(!is_array($detalle) || count($detalle) == 0) {
        $response->getBody()->write(json_encode([
            'error' => 'Detalle vacío',
            'detalle' => 'El campo detalle debe contener al menos un producto'
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
    }

    $pdo = getDB();

    try {
        // Empresas
        $stmtEmpresa = $pdo->prepare("SELECT id FROM empresas WHERE id = ?");
        $stmtEmpresa->execute([$codigo]);
        if(!$stmtEmpresa->fetch()) {
            throw new Exception("Código de empresa inválido");
        }

        // Codigo
        $codigo_confirm = substr(bin2hex(random_bytes(4)), 0, 8);
        $iva = round($montototal * 0.13, 2);
        $it = round($montototal * 0.03, 2);

        $pdo->beginTransaction();

        // Insertar transacción
        $stmt = $pdo->prepare("INSERT INTO transacciones 
            (codigo, codoperacion, fecha, montototal, codigo_confirm, estado)
            VALUES (?, ?, ?, ?, ?, 'pendiente')");
        $stmt->execute([$codigo, $codoperacion, $fecha, $montototal, $codigo_confirm]);
        $transaccion_id = $pdo->lastInsertId();

        if (!$transaccion_id) {
            throw new Exception("No se pudo obtener el ID de la transacción");
        }

        // productos
        $stmtDetalle = $pdo->prepare("INSERT INTO detalle_transacciones 
            (transaccion_id, codigo, codproducto, descripcion, cantidad, monto)
            VALUES (?, ?, ?, ?, ?, ?)");
        foreach($detalle as $item) {
            $stmtDetalle->execute([
                (int)$transaccion_id,
                $codigo,
                (int)$item['codproducto'],
                $item['descripcion'],
                (int)$item['cantidad'],
                (float)$item['monto']
            ]);
        }

        // Insertar en tabla banco
        $stmtBanco = $pdo->prepare("INSERT INTO banco 
            (codigo_confirm, codigo, iva, it) 
            VALUES (?, ?, ?, ?)");
        $stmtBanco->execute([$codigo_confirm, $codigo, $iva, $it]);

        $pdo->commit();

        $response->getBody()->write(json_encode([
            'mensaje' => 'Transacción registrada correctamente',
            'codigo_confirm' => $codigo_confirm
        ]));

    } catch(Exception $e) {
        $pdo->rollBack();
        $response->getBody()->write(json_encode([
            'error' => 'Error al registrar la transacción',
            'detalle' => $e->getMessage()
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
    }

    return $response->withHeader('Content-Type', 'application/json');
});

// Endpoint para consultar impuestos por código_confirm
$app->get('/impuestos/{codigo_confirm}', function(Request $request, Response $response, $args) {
    $codigo_confirm = $args['codigo_confirm'];
    $pdo = getDB();

    $stmt = $pdo->prepare("SELECT iva, it FROM banco WHERE codigo_confirm = ?");
    $stmt->execute([$codigo_confirm]);
    $impuestos = $stmt->fetch(PDO::FETCH_ASSOC);

    if($impuestos) {
        $response->getBody()->write(json_encode($impuestos));
    } else {
        $response->getBody()->write(json_encode(['error' => 'Código no encontrado']));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
    }

    return $response->withHeader('Content-Type', 'application/json');
});

// Endpoint para confirmar pago
$app->post('/confirmar', function(Request $request, Response $response) {
    $body = $request->getBody()->getContents();
    $data = json_decode($body, true);

    if(!isset($data['codigo_confirm'], $data['codigo_pago'])) {
        $response->getBody()->write(json_encode([
            'error' => 'JSON incompleto',
            'detalle' => 'Faltan campos obligatorios: codigo_confirm y codigo_pago'
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
    }

    $codigo_confirm = $data['codigo_confirm'];
    $codigo_pago = $data['codigo_pago'];

    $pdo = getDB();

    try {
        // Actualizar estado de transacción
        $stmt = $pdo->prepare("UPDATE transacciones SET estado = 'pagado' WHERE codigo_confirm = ?");
        $stmt->execute([$codigo_confirm]);

        // Asegurar columna codigo_pago
        $pdo->exec("ALTER TABLE banco ADD COLUMN IF NOT EXISTS codigo_pago VARCHAR(50) DEFAULT NULL");

        $stmtPago = $pdo->prepare("UPDATE banco SET codigo_pago = ? WHERE codigo_confirm = ?");
        $stmtPago->execute([$codigo_pago, $codigo_confirm]);

        $response->getBody()->write(json_encode([
            'mensaje' => 'Transacción marcada como pagada',
            'codigo_confirm' => $codigo_confirm,
            'codigo_pago' => $codigo_pago
        ]));

    } catch(Exception $e) {
        $response->getBody()->write(json_encode([
            'error' => 'Error al confirmar el pago',
            'detalle' => $e->getMessage()
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
    }

    return $response->withHeader('Content-Type', 'application/json');
});

$app->run();
