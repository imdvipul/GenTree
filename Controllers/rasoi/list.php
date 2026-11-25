<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/schema_helper.php";

$user = getAuthUser();
$userId = (int)($user['id'] ?? 0);

// Ensure tables & seed data exist
ensureRasoiSchema($pdo);

$cuisine = isset($_GET['cuisine']) ? trim($_GET['cuisine']) : null;
$dietary = isset($_GET['dietary']) ? trim($_GET['dietary']) : null;
$search  = isset($_GET['search']) ? trim($_GET['search']) : null;

$sql = "
    SELECT r.id, r.slug, r.title, r.native_title, r.cuisine, r.dietary,
           r.prep_time, r.cook_time, r.servings, r.difficulty, r.image,
           r.description, r.ingredients, r.instructions, r.secret_tip, r.tags,
           r.is_curated, r.user_id, r.created_at,
           IF(f.id IS NOT NULL, 1, 0) AS is_favorite
    FROM rasoi_recipes r
    LEFT JOIN rasoi_favorites f ON f.recipe_id = r.id AND f.user_id = ?
    WHERE r.is_delete = 0
";

$params = [$userId];

if ($cuisine && strcasecmp($cuisine, 'All') !== 0) {
    $sql .= " AND LOWER(r.cuisine) = LOWER(?)";
    $params[] = $cuisine;
}

if ($dietary && strcasecmp($dietary, 'All') !== 0) {
    $sql .= " AND LOWER(r.dietary) = LOWER(?)";
    $params[] = $dietary;
}

if ($search !== null && $search !== '') {
    $like = '%' . $search . '%';
    $sql .= " AND (r.title LIKE ? OR r.native_title LIKE ? OR r.description LIKE ? OR r.tags LIKE ? OR r.ingredients LIKE ?)";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$sql .= " ORDER BY r.is_curated DESC, r.id ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$recipes = array_map(function ($row) {
    return [
        'id'           => $row['slug'], // String slug for frontend compatibility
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
}, $rows);

response(true, "Recipes fetched successfully", $recipes);
