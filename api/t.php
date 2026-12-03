<?php


$stmt = $pdo->prepare(
    "SELECT * FROM users WHERE id = :id"
);

$stmt->execute([
    ":id" => $id
]);

$user = $stmt->fetch();

?>