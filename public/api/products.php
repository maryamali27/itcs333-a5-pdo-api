<?php
declare(strict_types=1);

/**
 * ITCS333 A5 — products CRUD API (see README for the contract).
 * Every query uses PDO prepared statements; user input never reaches SQL text.
 */

header('Content-Type: application/json');

require_once __DIR__ . '/../../src/db.php';

/** Send a JSON response with the given status code and stop. */
function send_json(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

/** 404 response used for missing rows and for ids that cannot exist. */
function not_found(): void
{
    send_json(404, ['error' => 'not found']);
}

/**
 * Read ?id= as a positive integer.
 * Returns null when no id was given; anything that is not a positive
 * integer (e.g. "1 OR 1=1") is answered with 404, since no such row exists.
 */
function get_id(): ?int
{
    if (!isset($_GET['id'])) {
        return null;
    }
    $id = filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        not_found();
    }
    return $id;
}

/** Decode the JSON request body; null if it is missing or not a JSON object. */
function read_json_body(): ?array
{
    $data = json_decode((string) file_get_contents('php://input'), true);
    return is_array($data) ? $data : null;
}

/**
 * Validate product input.
 * Returns [errors, clean] where errors maps field => message.
 */
function validate_product(array $in): array
{
    $errors = [];
    $clean = [];

    // name: required string, 1–100 chars after trimming
    $name = $in['name'] ?? null;
    if (!is_string($name) || trim($name) === '') {
        $errors['name'] = 'name is required and must be a non-empty string';
    } elseif (mb_strlen(trim($name)) > 100) {
        $errors['name'] = 'name must be at most 100 characters';
    } else {
        $clean['name'] = trim($name);
    }

    // price: required number >= 0
    $price = $in['price'] ?? null;
    if ($price === null || is_bool($price) || !is_numeric($price) || !is_finite((float) $price)) {
        $errors['price'] = 'price is required and must be a number';
    } elseif ((float) $price < 0) {
        $errors['price'] = 'price must be >= 0';
    } else {
        $clean['price'] = (float) $price;
    }

    // stock: optional integer >= 0, default 0
    $stock = $in['stock'] ?? 0;
    $stockInt = is_bool($stock) ? false : filter_var($stock, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($stockInt === false) {
        $errors['stock'] = 'stock must be an integer >= 0';
    } else {
        $clean['stock'] = $stockInt;
    }

    return [$errors, $clean];
}

/** Send 422 with the validation errors. */
function validation_error(array $fields): void
{
    send_json(422, ['error' => 'validation', 'fields' => $fields]);
}

/** Normalise column types (MySQL returns strings) for consistent JSON. */
function format_row(array $row): array
{
    return [
        'id'    => (int) $row['id'],
        'name'  => (string) $row['name'],
        'price' => (float) $row['price'],
        'stock' => (int) $row['stock'],
    ];
}

/** Fetch one product by id, or null if it does not exist. */
function find_product(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row === false ? null : format_row($row);
}

try {
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'];
    $id = get_id();

    switch ($method) {
        case 'GET':
            if ($id !== null) {
                $product = find_product($pdo, $id);
                if ($product === null) {
                    not_found();
                }
                send_json(200, $product);
            }
            $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products ORDER BY id');
            $stmt->execute();
            send_json(200, array_map('format_row', $stmt->fetchAll()));
            break;

        case 'POST':
            $body = read_json_body();
            if ($body === null) {
                validation_error(['body' => 'request body must be a JSON object']);
            }
            [$errors, $clean] = validate_product($body);
            if ($errors) {
                validation_error($errors);
            }
            $stmt = $pdo->prepare('INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)');
            $stmt->execute([':name' => $clean['name'], ':price' => $clean['price'], ':stock' => $clean['stock']]);
            send_json(201, find_product($pdo, (int) $pdo->lastInsertId()));
            break;

        case 'PUT':
            if ($id === null) {
                send_json(400, ['error' => 'id is required']);
            }
            $existing = find_product($pdo, $id);
            if ($existing === null) {
                not_found();
            }
            $body = read_json_body();
            if ($body === null) {
                validation_error(['body' => 'request body must be a JSON object']);
            }
            // Fields left out of the body keep their current values.
            [$errors, $clean] = validate_product(array_merge($existing, $body));
            if ($errors) {
                validation_error($errors);
            }
            $stmt = $pdo->prepare('UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id');
            $stmt->execute([':name' => $clean['name'], ':price' => $clean['price'], ':stock' => $clean['stock'], ':id' => $id]);
            send_json(200, find_product($pdo, $id));
            break;

        case 'DELETE':
            if ($id === null) {
                send_json(400, ['error' => 'id is required']);
            }
            $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
            $stmt->execute([':id' => $id]);
            if ($stmt->rowCount() === 0) {
                not_found();
            }
            send_json(200, ['deleted' => true]);
            break;

        default:
            header('Allow: GET, POST, PUT, DELETE');
            send_json(405, ['error' => 'method not allowed']);
    }
} catch (Throwable $e) {
    // Never leak SQL or stack traces to the client.
    send_json(500, ['error' => 'server error']);
}
