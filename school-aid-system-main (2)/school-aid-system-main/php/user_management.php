<?php
// ============================================================
//  Bootstrap
// ============================================================
header('Content-Type: text/html; charset=UTF-8');
include "core/core.php";
include "core/db_connection.php";
include "header.php";

if (!is_logged_in()) {
    header("Location: " . BASE_URL . "/login/index.php");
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
    'sanitaeter'  => ['label' => 'Sanit&auml;ter',  'color' => '#2ecc71'],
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

function normalise_user_id_list($value): array
{
    $decoded = is_string($value) ? json_decode($value, true) : $value;
    if (!is_array($decoded)) {
        return [];
    }

    $ids = [];
    foreach ($decoded as $id) {
        if (is_numeric($id) && (int) $id > 0) {
            $ids[] = (int) $id;
        }
    }

    return array_values(array_unique($ids));
}

function table_exists(PDO $pdo, string $table): bool
{
    return !empty(db_query($pdo, "SHOW TABLES LIKE :table", ['table' => $table]));
}

/**
 * Remove a user from every shift assignment. Backups move up where possible.
 */
function remove_user_from_shifts(PDO $pdo, int $user_id): void
{
    $shifts = db_query(
        $pdo,
        "SELECT id, leader_id, backpack_id, protocol_id, medics,
                b_leader_id, b_backpack_id, b_protocol_id, b_medics
         FROM shifts",
        []
    );
    $update = $pdo->prepare(
        "UPDATE shifts
         SET leader_id = :leader_id,
             backpack_id = :backpack_id,
             protocol_id = :protocol_id,
             medics = :medics,
             b_leader_id = :b_leader_id,
             b_backpack_id = :b_backpack_id,
             b_protocol_id = :b_protocol_id,
             b_medics = :b_medics
         WHERE id = :id"
    );

    foreach ($shifts as $shift) {
        foreach ([['leader_id', 'b_leader_id'], ['backpack_id', 'b_backpack_id'], ['protocol_id', 'b_protocol_id']] as $fields) {
            [$activeField, $backupField] = $fields;
            $activeId = !empty($shift[$activeField]) ? (int) $shift[$activeField] : null;
            $backupId = !empty($shift[$backupField]) ? (int) $shift[$backupField] : null;

            if ($activeId === $user_id) {
                $shift[$activeField] = ($backupId && $backupId !== $user_id) ? $backupId : null;
                $shift[$backupField] = null;
            } elseif ($backupId === $user_id) {
                $shift[$backupField] = null;
            }
        }

        $medics = normalise_user_id_list($shift['medics'] ?? '[]');
        $backupMedics = normalise_user_id_list($shift['b_medics'] ?? '[]');
        $deletedWasMedic = in_array($user_id, $medics, true);

        $medics = array_values(array_filter($medics, fn($id) => $id !== $user_id));
        $backupMedics = array_values(array_filter($backupMedics, fn($id) => $id !== $user_id));

        if ($deletedWasMedic && !empty($backupMedics)) {
            $promotedMedic = array_shift($backupMedics);
            if (!in_array($promotedMedic, $medics, true)) {
                $medics[] = $promotedMedic;
            }
        }

        $update->execute([
            'leader_id' => $shift['leader_id'] ?: null,
            'backpack_id' => $shift['backpack_id'] ?: null,
            'protocol_id' => $shift['protocol_id'] ?: null,
            'medics' => json_encode(array_values(array_unique($medics))),
            'b_leader_id' => $shift['b_leader_id'] ?: null,
            'b_backpack_id' => $shift['b_backpack_id'] ?: null,
            'b_protocol_id' => $shift['b_protocol_id'] ?: null,
            'b_medics' => json_encode(array_values(array_unique($backupMedics))),
            'id' => (int) $shift['id'],
        ]);
    }
}

function delete_user_and_relations(PDO $pdo, int $user_id): void
{
    $pdo->beginTransaction();

    try {
        remove_user_from_shifts($pdo, $user_id);

        if (table_exists($pdo, 'absence_notifications')) {
            db_query($pdo, "DELETE FROM absence_notifications WHERE user_id = :id", ['id' => $user_id]);
        }
        if (table_exists($pdo, 'absences')) {
            db_query($pdo, "DELETE FROM absences WHERE user_id = :id", ['id' => $user_id]);
        }

        db_query($pdo, "DELETE FROM users WHERE id = :id", ['id' => $user_id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// ============================================================
//  POST – create user
// ============================================================
$success_message = '';
$error_message   = '';
$user_info_modal = null;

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
                "SELECT username, role FROM users WHERE id = :id",
                ['id' => $user_id]
            )[0] ?? null;

            if ($row === null) {
                throw new Exception("Benutzer wurde nicht gefunden.");
            }
            if ((int) $row['role'] === 2) {
                throw new Exception("Admin-Benutzer koennen nicht geloescht werden.");
            }

            delete_user_and_relations($pdo, $user_id);
            $success_message = "Benutzer " . $row['username'] . " wurde geloescht und aus allen Schichten entfernt.";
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
?>

<?php /* ======================================================
   Flash messages
   ====================================================== */ ?>
<?php if ($success_message !== ''): ?>
    <div style="color:green;margin-bottom:10px;"><?= htmlspecialchars($success_message) ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div style="color:red;margin-bottom:10px;"><?= $error_message ?></div>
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
<div id="user-info-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center;padding:24px;z-index:1000;">
    <div style="width:min(560px,100%);background:#fff;border-radius:12px;box-shadow:0 18px 40px rgba(0,0,0,.2);padding:24px;">

        <div style="display:flex;justify-content:space-between;align-items:start;gap:16px;margin-bottom:16px;">
            <div>
                <h3 style="margin:0 0 6px;"><?= htmlspecialchars($modal['title']) ?></h3>
                <p style="margin:0;color:#555;">Diese Daten bitte direkt an den Benutzer weitergeben.</p>
            </div>
            <button type="button" onclick="closeUserInfoModal()" style="background:transparent;border:none;font-size:22px;line-height:1;cursor:pointer;color:#666;">&times;</button>
        </div>

        <div style="display:grid;gap:10px;">
            <p style="margin:0;"><strong>Benutzername:</strong> <?= htmlspecialchars($modal['username']) ?></p>
            <p style="margin:0;"><strong>Name:</strong> <?= htmlspecialchars($modal['name'] !== '' ? $modal['name'] : '-') ?></p>
            <?php if (!$is_simple): ?>
                <p style="margin:0;"><strong>E-Mail:</strong> <?= htmlspecialchars($modal['email']) ?></p>
                <p style="margin:0;"><strong>Geschlecht:</strong> <?= $modal['gender'] == 1 ? 'M&auml;nnlich' : 'Weiblich' ?></p>
                <p style="margin:0;"><strong>Klasse:</strong> <?= htmlspecialchars($modal['class'] !== '' ? $modal['class'] : '-') ?></p>
            <?php endif; ?>
            <p style="margin:0;"><strong>Rolle:</strong> <?= $ROLE_LABEL_MAP[(string) $modal['role']] ?? htmlspecialchars((string) $modal['role']) ?></p>
            <p style="margin:0;"><strong>Passwort:</strong> <code style="font-size:1.05em;"><?= htmlspecialchars($modal['password_visible']) ?></code></p>
            <p style="margin:0;"><strong>Passwort-Reset aktiv:</strong> <?= !empty($modal['password_reset']) ? 'Ja' : 'Nein' ?></p>
            <?php if (!$is_simple): ?>
                <p style="margin:0;"><strong>Funktionen:</strong> <?= htmlspecialchars($tag_names ? implode(', ', $tag_names) : 'Keine') ?></p>
            <?php endif; ?>
        </div>

        <div style="display:flex;justify-content:flex-end;margin-top:20px;">
            <button type="button" onclick="closeUserInfoModal()" style="background:#0058BC;color:#fff;border:none;padding:10px 18px;border-radius:6px;cursor:pointer;">Schlie&szlig;en</button>
        </div>

    </div>
</div>
<?php endif; ?>

<?php /* ======================================================
   Create-user form
   ====================================================== */ ?>
<h3>Benutzer erstellen</h3>

<form method="POST" style="display:flex;flex-direction:column;gap:12px;max-width:400px;">
    <input type="hidden" name="action" value="create">

    <label>Benutzername:
        <input type="text" name="username" required style="display:block;width:100%;margin-top:4px;">
    </label>

    <label>Name:
        <input type="text" name="name" style="display:block;width:100%;margin-top:4px;">
    </label>

    <label>Rolle:
        <select name="role" id="create-role-select" required onchange="updateCreateForm(this.value)" style="display:block;width:100%;margin-top:4px;">
            <option value="">-- Rolle w&auml;hlen --</option>
            <option value="2">Admin</option>
            <option value="1">Sanit&auml;ter</option>
            <option value="0">Sekretariat</option>
        </select>
    </label>

    <?php /* Extra fields only shown for Sanitäter */ ?>
    <div id="create-sanitaeter-fields" style="display:none;">
        <div style="display:flex;flex-direction:column;gap:12px;">
            <label>Klasse:
                <input type="text" name="class" style="display:block;width:100%;margin-top:4px;" placeholder="z.B. 10A">
            </label>
            <label>E-Mail:
                <input type="email" name="email" style="display:block;width:100%;margin-top:4px;">
            </label>
            <label>Geschlecht:
                <select name="gender" style="display:block;width:100%;margin-top:4px;">
                    <option value="">-- Geschlecht w&auml;hlen --</option>
                    <option value="1">M&auml;nnlich</option>
                    <option value="0">Weiblich</option>
                </select>
            </label>
        </div>
    </div>

    <div id="create-tags-fieldset" style="display:none;">
        <fieldset style="padding:10px 16px;">
            <legend>Funktionen:</legend>
            <?php if (empty($all_tags)): ?>
                <p style="color:gray;margin:0;">Keine Funktionen in der Datenbank gefunden.</p>
            <?php else: ?>
                <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:6px;">
                    <?php foreach ($all_tags as $tag): ?>
                        <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;">
                            <input type="checkbox" name="tags[]" value="<?= $tag['id'] ?>">
                            <span style="background:#<?= htmlspecialchars($tag['color']) ?>;color:#fff;padding:2px 10px;border-radius:12px;font-size:.85em;">
                                <?= htmlspecialchars($tag['name']) ?>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </fieldset>
    </div>

    <div>
        <button type="submit">Benutzer erstellen</button>
    </div>
</form>

<hr style="margin:40px 0;">

<?php /* ======================================================
   User list
   ====================================================== */ ?>
<h3>Alle Benutzer</h3>

<?php if (empty($all_users)): ?>
    <p>Keine Benutzer gefunden.</p>
<?php else: ?>

    <?php foreach ($ROLE_CONFIG as $role_key => $config):
        if (empty($users_by_role[$role_key])) continue;
    ?>
        <div style="margin-bottom:40px;">

            <?php /* ── Category header ── */ ?>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;border-bottom:2px solid <?= $config['color'] ?>;padding-bottom:8px;">
                <h4 style="margin:0;color:<?= $config['color'] ?>;">
                    <?= $config['label'] ?> (<?= count($users_by_role[$role_key]) ?>)
                </h4>
                <button type="button"
                    id="category-toggle-btn-<?= $role_key ?>"
                    onclick="toggleCategory('<?= $role_key ?>')"
                    style="width:38px;height:38px;display:inline-flex;align-items:center;justify-content:center;border:1px solid <?= $config['color'] ?>;background:#fff;color:<?= $config['color'] ?>;border-radius:8px;cursor:pointer;font-size:18px;font-weight:bold;"
                    aria-label="Kategorie ein- oder ausklappen"
                >&#9660;</button>
            </div>

            <?php /* ── User cards ── */ ?>
            <div id="category-users-<?= $role_key ?>" style="display:grid;grid-template-columns:1fr;gap:16px;margin-top:16px;">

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
                <div style="border:1px solid #ddd;border-radius:8px;padding:16px;background:#fafafa;box-shadow:0 2px 4px rgba(0,0,0,.1);">

                    <?php /* Card header */ ?>
                    <div style="display:flex;justify-content:space-between;align-items:start;gap:12px;flex-wrap:wrap;">
                        <div style="flex:1 1 220px;">
                            <h5 style="margin:0 0 4px;font-size:1.1em;color:#333;"><?= htmlspecialchars($user['username']) ?></h5>
                            <p style="margin:0;color:#666;font-size:.9em;">
                                <?= htmlspecialchars($user['name'] ?? '-') ?>
                                <?php if (!$is_simple && $user_class !== ''): ?>
                                    &nbsp;&middot;&nbsp;<span style="font-style:italic;"><?= htmlspecialchars($user_class) ?></span>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <?php if (!$is_simple): ?>
                                <div style="background:<?= $config['color'] ?>;color:#fff;padding:4px 12px;border-radius:4px;font-size:.85em;font-weight:bold;">
                                    <?= $user['gender'] == 1 ? 'M&auml;nnlich' : 'Weiblich' ?>
                                </div>
                            <?php endif; ?>
                            <button type="button"
                                id="toggle-btn-<?= $uid ?>"
                                onclick="toggleUserDetails(<?= $uid ?>)"
                                style="width:38px;height:38px;display:inline-flex;align-items:center;justify-content:center;border:1px solid #0058BC;background:#fff;color:#0058BC;border-radius:8px;cursor:pointer;font-size:18px;font-weight:bold;"
                                aria-label="Benutzerdetails ein- oder ausklappen"
                            >&#9654;</button>
                        </div>
                    </div>

                    <?php /* Expandable edit/delete forms */ ?>
                    <form method="POST" id="delete-user-form-<?= $uid ?>" data-username="<?= htmlspecialchars($user['username'], ENT_QUOTES) ?>" onsubmit="return confirmDeleteUser(this)" style="display:none;">
                        <input type="hidden" name="action" value="delete_user">
                        <input type="hidden" name="user_id" value="<?= $uid ?>">
                    </form>

                    <form method="POST" style="margin-top:16px;">
                        <input type="hidden" name="action"   value="edit_user">
                        <input type="hidden" name="user_id"  value="<?= $uid ?>">

                        <div id="user-details-<?= $uid ?>" style="display:none;padding-top:16px;border-top:1px solid #eee;">
                            <div id="edit-fields-<?= $uid ?>" style="display:grid;gap:8px;">

                                <label>Benutzername:
                                    <input data-edit-field type="text" name="username" value="<?= htmlspecialchars($user['username']) ?>" required disabled style="display:block;width:100%;margin-top:4px;">
                                </label>

                                <label>Name:
                                    <input data-edit-field type="text" name="name" value="<?= htmlspecialchars($user['name'] ?? '') ?>" disabled style="display:block;width:100%;margin-top:4px;">
                                </label>

                                <?php if (!$is_simple): ?>
                                    <label>Klasse:
                                        <input data-edit-field type="text" name="class" value="<?= htmlspecialchars($user_class) ?>" disabled style="display:block;width:100%;margin-top:4px;" placeholder="z.B. 10A">
                                    </label>
                                    <label>E-Mail:
                                        <input data-edit-field type="email" name="email" value="<?= htmlspecialchars($user['email'] ?? '') ?>" disabled style="display:block;width:100%;margin-top:4px;">
                                    </label>
                                    <label>Geschlecht:
                                        <select data-edit-field name="gender" disabled style="display:block;width:100%;margin-top:4px;">
                                            <option value="">-- Geschlecht w&auml;hlen --</option>
                                            <option value="1" <?= $user['gender'] == 1 ? 'selected' : '' ?>>M&auml;nnlich</option>
                                            <option value="0" <?= $user['gender'] == 0 ? 'selected' : '' ?>>Weiblich</option>
                                        </select>
                                    </label>
                                <?php endif; ?>

                                <label>Passwort:
                                    <input data-edit-field type="text" name="password_visible" value="<?= htmlspecialchars($display_pw) ?>" disabled style="display:block;width:100%;margin-top:4px;">
                                </label>

                                <label>Rolle:
                                    <select data-edit-field name="role" required disabled style="display:block;width:100%;margin-top:4px;">
                                        <option value="2" <?= $user['role'] == 2 ? 'selected' : '' ?>>Admin</option>
                                        <option value="1" <?= $user['role'] == 1 ? 'selected' : '' ?>>Sanit&auml;ter</option>
                                        <option value="0" <?= $user['role'] == 0 ? 'selected' : '' ?>>Sekretariat</option>
                                    </select>
                                </label>

                                <div style="display:flex;align-items:end;gap:8px;flex-wrap:wrap;">
                                    <div style="flex:1 1 220px;">
                                        <label style="display:block;">Passwort-Reset Status:
                                            <input type="text" value="<?= !empty($user['password_reset']) ? 'Aktiv' : 'Inaktiv' ?>" disabled style="display:block;width:100%;margin-top:4px;">
                                        </label>
                                    </div>
                                    <button type="submit" name="reset_password" value="1" style="background:#b8860b;color:#fff;border:none;padding:8px 16px;border-radius:4px;cursor:pointer;">
                                        Passwort resetten
                                    </button>
                                </div>

                                <?php if (!$is_simple && !empty($all_tags)): ?>
                                    <div>
                                        <p style="margin:0 0 8px;font-weight:bold;font-size:.9em;color:#555;">Funktionen:</p>
                                        <div style="display:flex;flex-wrap:wrap;gap:8px;">
                                            <?php foreach ($all_tags as $tag): ?>
                                                <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;color:#000;">
                                                    <input data-edit-field type="checkbox" name="tags[]" value="<?= $tag['id'] ?>"
                                                        <?= in_array((int) $tag['id'], $user_tag_ids, true) ? 'checked' : '' ?> disabled>
                                                    <span style="background:#<?= htmlspecialchars($tag['color']) ?>;color:#fff;padding:3px 10px;border-radius:12px;font-size:.85em;">
                                                        <?= htmlspecialchars($tag['name']) ?>
                                                    </span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php endif; ?>

                            </div>

                            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:16px;flex-wrap:wrap;">
                                <?php if ((int) $user['role'] !== 2): ?>
                                    <button type="submit" form="delete-user-form-<?= $uid ?>" style="background:#c0392b;color:#fff;border:none;padding:8px 16px;border-radius:4px;cursor:pointer;">
                                        L&ouml;schen
                                    </button>
                                <?php endif; ?>
                                <button type="button" onclick="toggleUserEdit(<?= $uid ?>, true)" style="background:#555;color:#fff;border:none;padding:8px 16px;border-radius:4px;cursor:pointer;">
                                    Bearbeiten
                                </button>
                                <button type="submit" id="save-btn-<?= $uid ?>" disabled style="background:#0058BC;color:#fff;border:none;padding:8px 16px;border-radius:4px;cursor:pointer;opacity:.6;">
                                    Speichern
                                </button>
                            </div>
                        </div>
                    </form>

                </div>
                <?php endforeach; ?>

            </div>
        </div>
    <?php endforeach; ?>

<?php endif; ?>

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
function toggleUserEdit(userId, isEditing) {
    var container  = document.getElementById('edit-fields-' + userId);
    var saveButton = document.getElementById('save-btn-'    + userId);
    if (!container || !saveButton) return;

    container.querySelectorAll('[data-edit-field]').forEach(function (f) {
        f.disabled = !isEditing;
    });
    saveButton.disabled      = !isEditing;
    saveButton.style.opacity = isEditing ? '1' : '.6';
}

function confirmDeleteUser(form) {
    var username = form.getAttribute('data-username') || '';
    return confirm('Benutzer "' + username + '" wirklich loeschen? Alle Schicht-Zuordnungen werden entfernt.');
}

// ── Info modal ───────────────────────────────────────────────
function closeUserInfoModal() {
    var modal = document.getElementById('user-info-modal');
    if (modal) modal.style.display = 'none';
}
</script>
