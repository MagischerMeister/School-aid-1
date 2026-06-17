<?php
// ============================================================
//  Bootstrap
// ============================================================
header('Content-Type: text/html; charset=UTF-8');
require_once __DIR__ . "/../php/core/core.php";
require_once __DIR__ . "/../php/core/db_connection.php";
require_once __DIR__ . "/../php/csv_import.php";

if (!is_logged_in()) {
    header("Location: " . BASE_URL . "/login/");
    exit();
}

// ============================================================
//  DB migrations
// ============================================================
ensure_visible_password_column($pdo);

try {
    $pdo->exec("ALTER TABLE users ADD COLUMN `class` VARCHAR(50) NOT NULL DEFAULT ''");
} catch (PDOException $e) {
    // Column already exists – ignore
}

// ============================================================
//  Config
// ============================================================

// Role IDs whose users only see: username, name, password, password-reset
$SIMPLE_ROLES = ['0', '2']; // Sekretariat, Admin

$ROLE_GROUP_MAP = [
    '0' => 'sekretariat',
    '1' => 'sanitaeter',
    '2' => 'admin',
];

$ROLE_LABEL_MAP = [
    '0' => 'Sekretariat',
    '1' => 'Sanit&auml;ter',
    '2' => 'Admin',
];

$ROLE_CONFIG = [
    'admin'       => ['label' => 'Administratoren', 'color' => '#e74c3c'],
    'sekretariat' => ['label' => 'Sekretariat',     'color' => '#3498db'],
    'sanitaeter'  => ['label' => 'Sanitäter',  'color' => '#2ecc71'],
];

// ============================================================
//  Data
// ============================================================
$all_tags = db_query($pdo, "SELECT * FROM tags ORDER BY name", []);

$tag_map = [];
foreach ($all_tags as $tag) {
    $tag_map[$tag['id']] = $tag;
}

// ============================================================
//  Helpers
// ============================================================

/**
 * Build a normalised user-info array for the post-action modal.
 */
function build_modal(string $title, $id, string $username, string $name,
                     string $email, $gender, string $role, array $tags,
                     string $password_visible, int $password_reset, string $class): array
{
    return compact('title', 'id', 'username', 'name', 'email', 'gender',
                   'role', 'tags', 'password_visible', 'password_reset', 'class');
}

/**
 * Strip fields that don't apply to simple roles (Sekretariat / Admin).
 */
function sanitise_for_role(string $role, array $SIMPLE_ROLES,
                            string &$email, &$gender, array &$tags, string &$class): void
{
    if (in_array($role, $SIMPLE_ROLES, true)) {
        $email  = '';
        $gender = null;
        $tags   = [];
        $class  = '';
    }
}

/**
 * Remove a user from every shift assignment before deleting the account.
 */
function remove_user_from_shifts(PDO $pdo, int $user_id): void
{
    db_query($pdo,
        "UPDATE shifts
         SET leader_id = IF(leader_id = ?, NULL, leader_id),
             backpack_id = IF(backpack_id = ?, NULL, backpack_id),
             protocol_id = IF(protocol_id = ?, NULL, protocol_id),
             b_leader_id = IF(b_leader_id = ?, NULL, b_leader_id),
             b_backpack_id = IF(b_backpack_id = ?, NULL, b_backpack_id),
             b_protocol_id = IF(b_protocol_id = ?, NULL, b_protocol_id)",
        [$user_id, $user_id, $user_id, $user_id, $user_id, $user_id]
    );

    $shifts = db_query($pdo, "SELECT id, medics, b_medics FROM shifts", []);
    $update = $pdo->prepare("UPDATE shifts SET medics = :medics, b_medics = :b_medics WHERE id = :id");

    foreach ($shifts as $shift) {
        $medics = json_decode($shift['medics'] ?? '[]', true);
        $b_medics = json_decode($shift['b_medics'] ?? '[]', true);

        $medics = is_array($medics) ? array_values(array_filter(
            array_map('intval', array_filter($medics, 'is_numeric')),
            fn($id) => $id !== $user_id
        )) : [];

        $b_medics = is_array($b_medics) ? array_values(array_filter(
            array_map('intval', array_filter($b_medics, 'is_numeric')),
            fn($id) => $id !== $user_id
        )) : [];

        $update->execute([
            'medics' => json_encode($medics),
            'b_medics' => json_encode($b_medics),
            'id' => (int) $shift['id'],
        ]);
    }
}

// ============================================================
//  POST – create user
// ============================================================
$success_message = '';
$error_message   = '';
$user_info_modal = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_users_csv') {
    if ((int)($_SESSION['role'] ?? 0) < 2) {
        $error_message = "Du hast keine Berechtigung fuer den CSV-Import.";
    } else {
        try {
            $rows = csv_import_read_uploaded_file(
                $_FILES['users_csv'] ?? [],
                ['name', 'username', 'type', 'class', 'email', 'tags', 'password']
            );
            $result = csv_import_users($pdo, $rows);
            $success_message = csv_import_summary('Benutzer-Import', $result);
        } catch (Throwable $e) {
            $error_message = "CSV-Import fehlgeschlagen: " . htmlspecialchars($e->getMessage());
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    $username = trim($_POST['username'] ?? '');
    $name     = trim($_POST['name']     ?? '');
    $email    = trim($_POST['email']    ?? '');
    $gender   = $_POST['gender']        ?? null;
    $role     = $_POST['role']          ?? '';
    $class    = trim($_POST['class']    ?? '');
    $tags     = $_POST['tags']          ?? [];

    sanitise_for_role($role, $SIMPLE_ROLES, $email, $gender, $tags, $class);

    if ($username === '' || $role === '') {
        $error_message = "Bitte Benutzername und Rolle ausf&uuml;llen.";
    } else {
        try {
            $generated_password = generate_random_password();
            $tags_json          = json_encode(array_map('intval', $tags));

            $result = db_query($pdo,
                "INSERT INTO users
                    (username, name, email, password, password_visible, gender, role, tags, password_reset, `class`)
                 VALUES
                    (:username, :name, :email, :password, :password_visible, :gender, :role, :tags, :password_reset, :class)",
                [
                    'username'         => $username,
                    'name'             => $name,
                    'email'            => $email,
                    'password'         => hash_password($generated_password),
                    'password_visible' => $generated_password,
                    'gender'           => $gender,
                    'role'             => $role,
                    'tags'             => $tags_json,
                    'password_reset'   => 1,
                    'class'            => $class,
                ]
            );

            $user_info_modal = build_modal(
                'Neuer Benutzer erstellt',
                $result['lastInsertId'] ?? null,
                $username, $name, $email, $gender, $role,
                array_map('intval', $tags), $generated_password, 1, $class
            );
            $success_message = "Benutzer erfolgreich erstellt.";
        } catch (Exception $e) {
            $error_message = "Fehler: " . $e->getMessage();
        }
    }
}

// ============================================================
//  POST – delete user
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_user') {
    $user_id = intval($_POST['user_id'] ?? 0);

    if ($user_id <= 0) {
        $error_message = "Ung&uuml;ltiger Benutzer.";
    } elseif ($user_id === (int) ($_SESSION['user_id'] ?? 0)) {
        $error_message = "Du kannst deinen eigenen Benutzer nicht l&ouml;schen.";
    } else {
        try {
            $user = db_query($pdo,
                "SELECT username FROM users WHERE id = :id",
                ['id' => $user_id]
            )[0] ?? null;

            if ($user === null) {
                throw new Exception("Benutzer wurde nicht gefunden.");
            }

            $pdo->beginTransaction();
            remove_user_from_shifts($pdo, $user_id);
            db_query($pdo, "DELETE FROM users WHERE id = :id", ['id' => $user_id]);
            $pdo->commit();

            $success_message = "Benutzer " . $user['username'] . " wurde gelöscht.";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_message = "Fehler: " . $e->getMessage();
        }
    }
}

// ============================================================
//  POST – edit / reset user
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_user') {
    $user_id          = intval($_POST['user_id']          ?? 0);
    $username         = trim($_POST['username']            ?? '');
    $name             = trim($_POST['name']                ?? '');
    $email            = trim($_POST['email']               ?? '');
    $gender           = $_POST['gender']                   ?? null;
    $role             = $_POST['role']                     ?? '';
    $class            = trim($_POST['class']               ?? '');
    $tags             = $_POST['tags']                     ?? [];
    $password_visible = trim($_POST['password_visible']    ?? '');
    $reset_password   = (($_POST['reset_password'] ?? '') === '1');
    $password_reset   = $reset_password ? 1 : 0;

    // When resetting password, reload all other fields from DB so nothing is lost
    if ($reset_password) {
        $row = db_query($pdo,
            "SELECT username, name, email, gender, role, tags, `class` FROM users WHERE id = :id",
            ['id' => $user_id]
        )[0] ?? null;

        if ($row !== null) {
            $username = $row['username'];
            $name     = $row['name']   ?? '';
            $email    = $row['email']  ?? '';
            $gender   = $row['gender'] ?? null;
            $role     = $row['role']   ?? '';
            $class    = $row['class']  ?? '';
            $decoded  = json_decode($row['tags'] ?? '[]', true);
            $tags     = is_array($decoded) ? array_map('intval', $decoded) : [];
        }
    }

    sanitise_for_role((string) $role, $SIMPLE_ROLES, $email, $gender, $tags, $class);

    if ($username === '') {
        $error_message = "Benutzername darf nicht leer sein.";
    } else {
        try {
            if ($reset_password) {
                $password_visible = generate_random_password();
            } elseif ($password_visible === '') {
                throw new Exception("Das Passwort darf nicht leer sein.");
            }

            $tags_json = json_encode(array_map('intval', $tags));

            db_query($pdo,
                "UPDATE users
                 SET username         = :username,
                     name             = :name,
                     email            = :email,
                     gender           = :gender,
                     role             = :role,
                     password_visible = :password_visible,
                     password         = :password,
                     password_reset   = :password_reset,
                     tags             = :tags,
                     `class`          = :class
                 WHERE id = :id",
                [
                    'username'         => $username,
                    'name'             => $name,
                    'email'            => $email,
                    'gender'           => $gender,
                    'role'             => $role,
                    'password_visible' => $password_visible,
                    'password'         => hash_password($password_visible),
                    'password_reset'   => $password_reset,
                    'tags'             => $tags_json,
                    'class'            => $class,
                    'id'               => $user_id,
                ]
            );
            $success_message = "Benutzer aktualisiert.";

            if ($reset_password) {
                $user_info_modal = build_modal(
                    'Neues Passwort generiert',
                    $user_id,
                    $username, $name, $email, $gender, $role,
                    array_map('intval', $tags), $password_visible, 1, $class
                );
            }
        } catch (Exception $e) {
            $error_message = "Fehler: " . $e->getMessage();
        }
    }
}

// ============================================================
//  POST – delete user
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_user') {
    $user_id = intval($_POST['user_id'] ?? 0);

    if (($_SESSION['role'] ?? 0) < 2) {
        $error_message = "Du hast keine Berechtigung, Benutzer zu l&ouml;schen.";
    } elseif ($user_id <= 0) {
        $error_message = "Ung&uuml;ltiger Benutzer.";
    } elseif ($user_id === (int) ($_SESSION['user_id'] ?? 0)) {
        $error_message = "Du kannst deinen eigenen Benutzer nicht l&ouml;schen.";
    } else {
        try {
            $row = db_query($pdo,
                "SELECT username FROM users WHERE id = :id",
                ['id' => $user_id]
            )[0] ?? null;

            if ($row === null) {
                throw new Exception("Benutzer wurde nicht gefunden.");
            }

            delete_user_and_relations($pdo, $user_id);
            $success_message = "Benutzer " . $row['username'] . " wurde gelöscht und aus allen Schichten entfernt.";
        } catch (Exception $e) {
            $error_message = "Fehler: " . htmlspecialchars($e->getMessage());
        }
    }
}

// ============================================================
//  Fetch all users + group by role
// ============================================================
$all_users = db_query($pdo,
    "SELECT id, username, name, email, gender, role, tags, password_visible, password_reset, `class`
     FROM users
     ORDER BY username",
    []
);

$users_by_role = ['admin' => [], 'sekretariat' => [], 'sanitaeter' => []];
foreach ($all_users as $user) {
    $group = $ROLE_GROUP_MAP[(string) $user['role']] ?? null;
    if ($group && isset($users_by_role[$group])) {
        $users_by_role[$group][] = $user;
    }
}

$GLOBALS['APP_STYLES_LOADED'] = true;
?>

<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Benutzer</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/users.css">
</head>
<body>
<?php require_once __DIR__ . "/../php/header.php"; ?>

<main class="app-page users-page">
<div class="page-head">
    <div>
        <h1>Benutzer</h1>
        <p class="muted">Konten, Rollen, Klassen und Qualifikationen verwalten.</p>
    </div>
</div>

<?php /* ======================================================
   Flash messages
   ====================================================== */ ?>
<?php if ($success_message !== ''): ?>
    <div class="message"><?= htmlspecialchars($success_message) ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="error"><?= $error_message ?></div>
<?php endif; ?>

<?php /* ======================================================
   Post-action info modal
   ====================================================== */ ?>
<?php if ($user_info_modal !== null):
    $modal     = $user_info_modal;
    $is_simple = in_array((string) $modal['role'], $SIMPLE_ROLES, true);
    $tag_names = array_values(array_filter(array_map(
        fn($id) => $tag_map[$id]['name'] ?? null,
        $modal['tags']
    )));
?>
<div id="user-info-modal" class="modal-backdrop">
    <div class="modal-card">

        <div class="modal-head">
            <div>
                <h3><?= htmlspecialchars($modal['title']) ?></h3>
                <p class="muted">Diese Daten bitte direkt an den Benutzer weitergeben.</p>
            </div>
            <button type="button" onclick="closeUserInfoModal()" class="modal-close">&times;</button>
        </div>

        <div class="modal-details">
            <p><strong>Benutzername:</strong> <?= htmlspecialchars($modal['username']) ?></p>
            <p><strong>Name:</strong> <?= htmlspecialchars($modal['name'] !== '' ? $modal['name'] : '-') ?></p>
            <?php if (!$is_simple): ?>
                <p><strong>E-Mail:</strong> <?= htmlspecialchars($modal['email']) ?></p>
                <p><strong>Geschlecht:</strong> <?= $modal['gender'] == 1 ? 'M&auml;nnlich' : 'Weiblich' ?></p>
                <p><strong>Klasse:</strong> <?= htmlspecialchars($modal['class'] !== '' ? $modal['class'] : '-') ?></p>
            <?php endif; ?>
            <p><strong>Rolle:</strong> <?= $ROLE_LABEL_MAP[(string) $modal['role']] ?? htmlspecialchars((string) $modal['role']) ?></p>
            <p><strong>Passwort:</strong> <code><?= htmlspecialchars($modal['password_visible']) ?></code></p>
            <p><strong>Passwort-Reset aktiv:</strong> <?= !empty($modal['password_reset']) ? 'Ja' : 'Nein' ?></p>
            <?php if (!$is_simple): ?>
                <p><strong>Funktionen:</strong> <?= htmlspecialchars($tag_names ? implode(', ', $tag_names) : 'Keine') ?></p>
            <?php endif; ?>
        </div>

        <div class="form-actions">
            <button type="button" onclick="closeUserInfoModal()">Schlie&szlig;en</button>
        </div>

    </div>
</div>
<?php endif; ?>

<?php /* ======================================================
   Create-user form
   ====================================================== */ ?>
<div class="user-layout">
<section class="user-create-panel">
<div class="panel-head">
    <div>
        <h2>Benutzer erstellen</h2>
        <p class="muted">Neue Konten anlegen und nur die passenden Felder je Rolle anzeigen.</p>
    </div>
</div>

<form method="POST" class="user-create-form">
    <input type="hidden" name="action" value="create">

    <div class="user-form-grid">
    <label>Benutzername
        <input type="text" name="username" required>
    </label>

    <label>Name
        <input type="text" name="name">
    </label>

    <label>Rolle
        <select name="role" id="create-role-select" required onchange="updateCreateForm(this.value)">
            <option value="">-- Rolle w&auml;hlen --</option>
            <option value="2">Admin</option>
            <option value="1">Sanit&auml;ter</option>
            <option value="0">Sekretariat</option>
        </select>
    </label>
    </div>

    <?php /* Extra fields only shown for Sanitäter */ ?>
    <div id="create-sanitaeter-fields" class="optional-fields">
        <div class="user-form-grid">
            <label>Klasse
                <input type="text" name="class" placeholder="z.B. 10A">
            </label>
            <label>E-Mail
                <input type="email" name="email">
            </label>
            <label>Geschlecht
                <select name="gender">
                    <option value="">-- Geschlecht w&auml;hlen --</option>
                    <option value="1">M&auml;nnlich</option>
                    <option value="0">Weiblich</option>
                </select>
            </label>
        </div>
    </div>

    <div id="create-tags-fieldset" class="optional-fields">
        <fieldset class="tag-fieldset">
            <legend>Funktionen</legend>
            <?php if (empty($all_tags)): ?>
                <p class="muted">Keine Funktionen in der Datenbank gefunden.</p>
            <?php else: ?>
                <div class="tag-options">
                    <?php foreach ($all_tags as $tag): ?>
                        <label class="tag-check">
                            <input type="checkbox" name="tags[]" value="<?= $tag['id'] ?>">
                            <span class="tag-chip" style="--tag-color:#<?= htmlspecialchars($tag['color']) ?>">
                                <?= htmlspecialchars($tag['name']) ?>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </fieldset>
    </div>

    <div class="form-actions">
        <button type="submit">Benutzer erstellen</button>
    </div>
</form>
</section>

<details class="user-create-panel compact-import">
<summary>Benutzer per CSV importieren</summary>
<p class="muted">Kopfzeile z.B. name,username,type,klasse,email,rollen. Alles ausser username ist optional; fehlende Felder bleiben leer.</p>
<form method="POST" enctype="multipart/form-data" class="user-create-form compact-import-form">
    <input type="hidden" name="action" value="import_users_csv">
    <div class="user-form-grid">
        <label>CSV-Datei
            <input type="file" name="users_csv" accept=".csv,text/csv" required>
        </label>
        <label>Beispiel
            <input type="text" value="Max Mustermann,max.mustermann,Sanitaeter,10A,max@example.de,2|3" readonly>
        </label>
    </div>
    <div class="form-actions">
        <button type="submit">CSV importieren</button>
    </div>
</form>
</details>

<div class="user-section-divider"></div>

<?php /* ======================================================
   User list
   ====================================================== */ ?>
<section class="users-list-panel">
<div class="panel-head">
    <div>
        <h2>Alle Benutzer</h2>
        <p class="muted">Nach Rollen gruppiert. Details bleiben eingeklappt, bis du sie brauchst.</p>
    </div>
</div>

<?php if (empty($all_users)): ?>
    <p>Keine Benutzer gefunden.</p>
<?php else: ?>

    <?php foreach ($ROLE_CONFIG as $role_key => $config):
        if (empty($users_by_role[$role_key])) continue;
    ?>
        <section class="role-section" style="--role-color:<?= $config['color'] ?>;">

            <?php /* ── Category header ── */ ?>
            <div class="role-header">
                <div class="role-title">
                    <span class="role-count"><?= count($users_by_role[$role_key]) ?></span>
                    <h4><?= $config['label'] ?></h4>
                </div>
                <button type="button"
                    id="category-toggle-btn-<?= $role_key ?>"
                    onclick="toggleCategory('<?= $role_key ?>')"
                    class="icon-toggle"
                    aria-label="Kategorie ein- oder ausklappen"
                >&#9660;</button>
            </div>

            <?php /* ── User cards ── */ ?>
            <div id="category-users-<?= $role_key ?>" class="user-card-list">

                <?php foreach ($users_by_role[$role_key] as $user):
                    $uid        = (int) $user['id'];
                    $is_simple  = in_array((string) $user['role'], $SIMPLE_ROLES, true);
                    $user_class = trim((string) ($user['class'] ?? ''));
                    $display_pw = trim((string) ($user['password_visible'] ?? ''));
                    if ($display_pw === '') $display_pw = $user['username'];

                    $user_tag_ids = [];
                    if (!empty($user['tags'])) {
                        $decoded = json_decode($user['tags'], true);
                        if (is_array($decoded)) $user_tag_ids = array_map('intval', $decoded);
                    }
                ?>
                <article class="user-card">

                    <?php /* Card header */ ?>
                    <div class="user-card-head">
                        <div class="user-identity">
                            <h5><?= htmlspecialchars($user['username']) ?></h5>
                            <p class="user-meta">
                                <?= htmlspecialchars($user['name'] ?? '-') ?>
                                <?php if (!$is_simple && $user_class !== ''): ?>
                                    &nbsp;&middot;&nbsp;<span style="font-style:italic;"><?= htmlspecialchars($user_class) ?></span>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="user-card-actions">
                            <?php if (!$is_simple): ?>
                                <span class="gender-pill">
                                    <?= $user['gender'] == 1 ? 'M&auml;nnlich' : 'Weiblich' ?>
                                </span>
                            <?php endif; ?>
                            <button type="button"
                                id="toggle-btn-<?= $uid ?>"
                                onclick="toggleUserDetails(<?= $uid ?>)"
                                class="icon-toggle"
                                aria-label="Benutzerdetails ein- oder ausklappen"
                            >&#9654;</button>
                        </div>
                    </div>

                    <?php /* Expandable edit/delete forms */ ?>
                    <form method="POST" id="delete-user-form-<?= $uid ?>" data-username="<?= htmlspecialchars($user['username'], ENT_QUOTES) ?>" onsubmit="return confirmDeleteUser(this)" class="user-delete-form">
                        <input type="hidden" name="action" value="delete_user">
                        <input type="hidden" name="user_id" value="<?= $uid ?>">
                    </form>

                    <form method="POST" class="user-edit-form">
                        <input type="hidden" name="action"   value="edit_user">
                        <input type="hidden" name="user_id"  value="<?= $uid ?>">

                        <div id="user-details-<?= $uid ?>" class="user-detail-panel">
                            <div id="edit-fields-<?= $uid ?>" class="user-edit-grid">

                                <label>Benutzername:
                                    <input data-edit-field type="text" name="username" value="<?= htmlspecialchars($user['username']) ?>" required>
                                </label>

                                <label>Name:
                                    <input data-edit-field type="text" name="name" value="<?= htmlspecialchars($user['name'] ?? '') ?>">
                                </label>

                                <?php if (!$is_simple): ?>
                                    <label>Klasse:
                                        <input data-edit-field type="text" name="class" value="<?= htmlspecialchars($user_class) ?>" placeholder="z.B. 10A">
                                    </label>
                                    <label>E-Mail:
                                        <input data-edit-field type="email" name="email" value="<?= htmlspecialchars($user['email'] ?? '') ?>">
                                    </label>
                                    <label>Geschlecht:
                                        <select data-edit-field name="gender">
                                            <option value="">-- Geschlecht w&auml;hlen --</option>
                                            <option value="1" <?= $user['gender'] == 1 ? 'selected' : '' ?>>M&auml;nnlich</option>
                                            <option value="0" <?= $user['gender'] == 0 ? 'selected' : '' ?>>Weiblich</option>
                                        </select>
                                    </label>
                                <?php endif; ?>

                                <label>Passwort:
                                    <input data-edit-field type="text" name="password_visible" value="<?= htmlspecialchars($display_pw) ?>">
                                </label>

                                <label>Rolle:
                                    <select data-edit-field name="role" required>
                                        <option value="2" <?= $user['role'] == 2 ? 'selected' : '' ?>>Admin</option>
                                        <option value="1" <?= $user['role'] == 1 ? 'selected' : '' ?>>Sanit&auml;ter</option>
                                        <option value="0" <?= $user['role'] == 0 ? 'selected' : '' ?>>Sekretariat</option>
                                    </select>
                                </label>

                                <div class="reset-row">
                                    <div>
                                        <label>Passwort-Reset Status:
                                            <input type="text" value="<?= !empty($user['password_reset']) ? 'Aktiv' : 'Inaktiv' ?>" disabled>
                                        </label>
                                    </div>
                                    <button type="submit" name="reset_password" value="1" class="secondary">
                                        Passwort resetten
                                    </button>
                                </div>

                                <?php if (!$is_simple && !empty($all_tags)): ?>
                                    <div class="tag-edit-group">
                                        <p>Funktionen:</p>
                                        <div class="tag-options">
                                            <?php foreach ($all_tags as $tag): ?>
                                                <label class="tag-check">
                                                    <input data-edit-field type="checkbox" name="tags[]" value="<?= $tag['id'] ?>"
                                                        <?= in_array((int) $tag['id'], $user_tag_ids, true) ? 'checked' : '' ?>>
                                                    <span class="tag-chip" style="--tag-color:#<?= htmlspecialchars($tag['color']) ?>">
                                                        <?= htmlspecialchars($tag['name']) ?>
                                                    </span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php endif; ?>

                            </div>

                            <div class="form-actions">
                                <button type="submit" form="delete-user-form-<?= $uid ?>" class="danger">
                                    L&ouml;schen
                                </button>
                                <button type="submit" id="save-btn-<?= $uid ?>">
                                    Speichern
                                </button>
                            </div>
                        </div>
                    </form>

                </article>
                <?php endforeach; ?>

            </div>
        </section>
    <?php endforeach; ?>

<?php endif; ?>
</section>
</div>

</main>

<script>
// ── Config ───────────────────────────────────────────────────
var SIMPLE_ROLES = ['0', '2']; // Sekretariat, Admin

// ── Create form: show/hide Sanitäter-only fields ─────────────
function updateCreateForm(roleValue) {
    var sanitaeterFields = document.getElementById('create-sanitaeter-fields');
    var tagsFieldset     = document.getElementById('create-tags-fieldset');
    var isSimple         = SIMPLE_ROLES.includes(roleValue);

    [sanitaeterFields, tagsFieldset].forEach(function (el) {
        if (!el) return;
        el.style.display = isSimple ? 'none' : 'block';
        el.querySelectorAll('input, select').forEach(function (f) { f.disabled = isSimple; });
    });
}

// Re-apply on page load (handles browser back-fill)
(function () {
    var sel = document.getElementById('create-role-select');
    if (sel && sel.value) updateCreateForm(sel.value);
}());

// ── Category collapse ────────────────────────────────────────
function toggleCategory(role) {
    var container = document.getElementById('category-users-' + role);
    var button    = document.getElementById('category-toggle-btn-' + role);
    if (!container || !button) return;

    var isOpen = container.style.display === 'grid';
    container.style.display = isOpen ? 'none' : 'grid';
    button.innerHTML = isOpen ? '&#9654;' : '&#9660;';
}

// ── User card expand ─────────────────────────────────────────
function toggleUserDetails(userId) {
    var details = document.getElementById('user-details-' + userId);
    var button  = document.getElementById('toggle-btn-'   + userId);
    if (!details || !button) return;

    var isOpen = details.style.display === 'block';
    details.style.display = isOpen ? 'none' : 'block';
    button.innerHTML = isOpen ? '&#9654;' : '&#9660;';
}

// ── Edit mode toggle ─────────────────────────────────────────
function confirmDeleteUser(form) {
    var username = form.getAttribute('data-username') || '';
    return confirm('Benutzer "' + username + '" wirklich löschen? Alle Schicht-Zuordnungen werden entfernt.');
}

// ── Info modal ───────────────────────────────────────────────
function closeUserInfoModal() {
    var modal = document.getElementById('user-info-modal');
    if (modal) modal.style.display = 'none';
}
</script>

</body>
</html>
