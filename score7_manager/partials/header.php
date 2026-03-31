<?php require_once __DIR__ . '/../functions.php'; ?>
<!doctype html>
<html lang="pt">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?= esc($pageTitle ?? APP_NAME) ?></title>
  <?php
    $stylesMtime = (int)@filemtime(__DIR__ . '/../assets/styles.css');
    $appMtime = (int)@filemtime(__DIR__ . '/../assets/app.js');
    $assetsVersion = (string)max($stylesMtime, $appMtime, 1);
  ?>
  <link rel="stylesheet" href="assets/styles.css?v=<?= esc($assetsVersion) ?>">
  <script defer src="assets/app.js?v=<?= esc($assetsVersion) ?>"></script>
</head>
<body>
