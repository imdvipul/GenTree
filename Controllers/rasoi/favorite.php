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
    $input = $_POST;
}

$idOrSlug = trim((string)($input['recipe_id'] ?? $input['slug'] ?? $input['id'] ?? ''));
if ($idOrSlug === '') {
    response(false, "recipe_id is required");
}

$stmt = $pdo->prepare("SELECT id, slug FROM rasoi_recipes WHERE is_delete = 0 AND (slug = ? OR id = ?) LIMIT 1");
$stmt->execute([$idOrSlug, is_numeric($idOrSlug) ? (int)$idOrSlug : 0]);
$recipe = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$recipe) {
    response(false, "Recipe not found", null, 404);
}

$recipeId = (int)$recipe['id'];

$check = $pdo->prepare("SELECT id FROM rasoi_favorites WHERE user_id = ? AND recipe_id = ? LIMIT 1");
$check->execute([$userId, $recipeId]);
$existing = $check->fetch(PDO::FETCH_ASSOC);

if ($existing) {
    $del = $pdo->prepare("DELETE FROM rasoi_favorites WHERE id = ?");
    $del->execute([$existing['id']]);
    $isFavorite = false;
} else {
    $ins = $pdo->prepare("INSERT INTO rasoi_favorites (user_id, recipe_id) VALUES (?, ?)");
    $ins->execute([$userId, $recipeId]);
    $isFavorite = true;
}

response(true, $isFavorite ? "Added to favorites" : "Removed from favorites", [
    'recipe_id'   => $recipe['slug'],
    'db_id'       => $recipeId,
    'is_favorite' => $isFavorite,
]);
