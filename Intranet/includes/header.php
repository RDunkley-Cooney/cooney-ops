<?php if (!isset($pageTitle)) { $pageTitle = 'Intranet'; } ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($pageTitle) ?> · Intranet</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/style.css">
</head>
<body>
<header class="topbar">
    <a class="topbar-home" href="<?= BASE_URL ?>/">Intranet</a>
    <?php if (!empty($breadcrumb)): ?>
        <nav class="breadcrumb"><?= $breadcrumb ?></nav>
    <?php endif; ?>
    <?php $__authedUser = function_exists('current_user') ? current_user() : null; ?>
    <?php if ($__authedUser): ?>
        <span class="topbar-user">
            <a href="<?= BASE_URL ?>/account.php"><?= h($__authedUser['DisplayName'] ?: $__authedUser['Username']) ?></a>
            <?php if (!empty($__authedUser['IsAdmin'])): ?><span class="topbar-admin-tag">admin</span> &middot; <a href="<?= BASE_URL ?>/admin/users/">Manage users</a> &middot; <a href="<?= BASE_URL ?>/admin/permissions/">Manage permissions</a> &middot; <a href="<?= BASE_URL ?>/admin/roles/">Manage roles</a><?php endif; ?>
            &middot; <a href="<?= BASE_URL ?>/logout.php">Log out</a>
        </span>
    <?php endif; ?>
</header>
<main class="page">
