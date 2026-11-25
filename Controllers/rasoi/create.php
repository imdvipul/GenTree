<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/schema_helper.php";

$user = getAuthUser();
$userId = (int)($user['id'] ?? 0);

ensureRasoiSchema($pdo);

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) {
    response(false, "Invalid JSON payload");
}

$title       = trim((string)($input['title'] ?? ''));
$cuisine     = trim((string)($input['cuisine'] ?? 'Gujarati'));
$dietary     = trim((string)($input['dietary'] ?? 'Vegetarian'));
$description = trim((string)($input['description'] ?? ''));
$ingredients = $input['ingredients'] ?? [];
$instructions = $input['instructions'] ?? [];

if ($title === '' || empty($ingredients) || empty($instructions)) {
    response(false, "Title, ingredients, and instructions are required");
}

$slugBase = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $title), '-'));
if ($slugBase === '') {
    $slugBase = 'recipe';
}
$slug = $slugBase . '-' . substr(uniqid(), -5);

$stmt = $pdo->prepare("
    INSERT INTO rasoi_recipes
    (slug, title, native_title, cuisine, dietary, prep_time, cook_time, servings, difficulty, image, description, ingredients, instructions, secret_tip, tags, user_id, is_curated)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
");

$stmt->execute([
    $slug,
    $title,
    isset($input['nativeTitle']) ? trim((string)$input['nativeTitle']) : null,
    $cuisine,
    $dietary,
    (int)($input['prepTime'] ?? 15),
    (int)($input['cookTime'] ?? 20),
    (int)($input['servings'] ?? 4),
    trim((string)($input['difficulty'] ?? 'Medium')),
    trim((string)($input['image'] ?? 'https://images.unsplash.com/photo-1546833999-b9f581a1996d?w=800&auto=format&fit=crop&q=80')),
    $description,
    json_encode($ingredients, JSON_UNESCAPED_UNICODE),
    json_encode($instructions, JSON_UNESCAPED_UNICODE),
    isset($input['secretTip']) ? trim((string)$input['secretTip']) : null,
    json_encode($input['tags'] ?? [], JSON_UNESCAPED_UNICODE),
    $userId,
]);

response(true, "Recipe created successfully", [
    'id'    => $slug,
    'db_id' => (int)$pdo->lastInsertId(),
    'slug'  => $slug,
]);
