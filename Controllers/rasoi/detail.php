<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/schema_helper.php";

$user = getAuthUser();
$userId = (int)($user['id'] ?? 0);

ensureRasoiSchema($pdo);

$idOrSlug = isset($_GET['id']) ? trim($_GET['id']) : (isset($_GET['slug']) ? trim($_GET['slug']) : '');
if ($idOrSlug === '') {
    response(false, "Recipe id or slug is required");
}

$sql = "
    SELECT r.id, r.slug, r.title, r.native_title, r.cuisine, r.dietary,
           r.prep_time, r.cook_time, r.servings, r.difficulty, r.image,
           r.description, r.ingredients, r.instructions, r.secret_tip, r.tags,
           r.is_curated, r.user_id, r.created_at,
           IF(f.id IS NOT NULL, 1, 0) AS is_favorite
    FROM rasoi_recipes r
    LEFT JOIN rasoi_favorites f ON f.recipe_id = r.id AND f.user_id = ?
    WHERE r.is_delete = 0 AND (r.slug = ? OR r.id = ?)
    LIMIT 1
";

$stmt = $pdo->prepare($sql);
$stmt->execute([$userId, $idOrSlug, is_numeric($idOrSlug) ? (int)$idOrSlug : 0]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    response(false, "Recipe not found", null, 404);
}

$recipe = [
    'id'           => $row['slug'],
    'db_id'        => (int)$row['id'],
    'slug'         => $row['slug'],
    'title'        => $row['title'],
    'nativeTitle'  => $row['native_title'],
    'cuisine'      => $row['cuisine'],
    'dietary'      => $row['dietary'],
    'prepTime'     => (int)$row['prep_time'],
    'cookTime'     => (int)$row['cook_time'],
    'servings'     => (int)$row['servings'],
    'difficulty'   => $row['difficulty'],
    'image'        => $row['image'],
    'description'  => $row['description'],
    'ingredients'  => json_decode($row['ingredients'] ?: '[]', true) ?: [],
    'instructions' => json_decode($row['instructions'] ?: '[]', true) ?: [],
    'secretTip'    => $row['secret_tip'],
    'tags'         => json_decode($row['tags'] ?: '[]', true) ?: [],
    'isCurated'    => (bool)$row['is_curated'],
    'isFavorite'   => (bool)$row['is_favorite'],
    'createdAt'    => $row['created_at'],
];

response(true, "Recipe detail fetched", $recipe);
