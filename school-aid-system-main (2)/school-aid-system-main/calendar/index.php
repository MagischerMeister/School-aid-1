<?php
require_once __DIR__ . "/../php/core/core.php";
require_once __DIR__ . "/../php/csv_import.php";
require_once __DIR__ . "/shift_repeat.php";

// Redirect if not logged in
if (!is_logged_in()) {
    header("Location: " . BASE_URL . "/login/index.php");
    exit();
}

ini_set('display_errors', 1);
error_reporting(E_ALL);
date_default_timezone_set('Europe/Berlin');

// ---------- EDIT PERMISSION HOOK ----------
// Only users with role 2 (admin) can edit
$canEdit = (isset($_SESSION['role']) && $_SESSION['role'] == 2);
// -------------------------------------------------------------

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$currentRole = (int)($_SESSION['role'] ?? 0);
$highlightOwnShifts = $currentRole === 1 && $currentUserId > 0;

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

function calendar_event_ids($value): array {
    if (is_string($value)) {
        $decoded = json_decode($value, true);
        $value = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($value)) return [];

    $ids = [];
    foreach ($value as $id) {
        if (is_numeric($id) && (int)$id > 0) {
            $ids[] = (int)$id;
        }
    }

    return array_values(array_unique($ids));
}

function calendar_shift_has_user(array $shift, int $userId): bool {
    if ($userId <= 0) return false;

    foreach (['leader_id', 'backpack_id', 'protocol_id', 'b_leader_id', 'b_backpack_id', 'b_protocol_id'] as $field) {
        if (!empty($shift[$field]) && (int)$shift[$field] === $userId) {
            return true;
        }
    }

    return in_array($userId, calendar_event_ids($shift['medics'] ?? []), true)
        || in_array($userId, calendar_event_ids($shift['b_medics'] ?? []), true);
}

$successMessage = '';
$errorMessage = '';
$repeatWeekStart = null;

csv_import_ensure_calendar_special_days($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_repeat_week') {
    if (!$canEdit) {
        $errorMessage = 'Du hast keine Berechtigung fuer die Wiederholung.';
    } else {
        try {
            $repeatWeekStart = calendar_repeat_save_week($pdo, (string)($_POST['week_start'] ?? date('Y-m-d')), $currentUserId);
            $successMessage = 'Vorlagenwoche gespeichert: ' . h(calendar_repeat_week_label($repeatWeekStart)) . '.';
        } catch (Throwable $e) {
            $errorMessage = 'Vorlagenwoche konnte nicht gespeichert werden: ' . h($e->getMessage());
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear_repeat_week') {
    if (!$canEdit) {
        $errorMessage = 'Du hast keine Berechtigung fuer die Wiederholung.';
    } else {
        try {
            calendar_repeat_clear_week($pdo);
            $repeatWeekStart = null;
            $successMessage = 'Vorlagenwoche entfernt.';
        } catch (Throwable $e) {
            $errorMessage = 'Vorlagenwoche konnte nicht entfernt werden: ' . h($e->getMessage());
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_calendar_ics') {
    if (!$canEdit) {
        $errorMessage = 'Du hast keine Berechtigung fuer den ICS-Import.';
    } else {
        try {
            $type = (string)($_POST['calendar_type'] ?? 'ferien');
            $content = csv_import_read_uploaded_ics($_FILES['calendar_ics'] ?? []);
            $result = csv_import_ics_days($pdo, $content, $type);
            $successMessage = csv_import_summary('Kalender-Import', $result);
        } catch (Throwable $e) {
            $errorMessage = 'ICS-Import fehlgeschlagen: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
        }
    }
}

try {
    $repeatResult = calendar_repeat_clone_due_weeks($pdo);
    if (($repeatResult['cloned_count'] ?? 0) > 0 && $successMessage === '') {
        $successMessage = 'Automatische Wiederholung: ' . (int)$repeatResult['cloned_count'] . ' Schicht(en) wurden geklont.';
    }
    $repeatWeekStart = calendar_repeat_selected_week($pdo);
} catch (Throwable $e) {
    if ($errorMessage === '') {
        $errorMessage = 'Automatische Wiederholung konnte nicht geprüft werden: ' . h($e->getMessage());
    }
}

$shifts = db_query(
    $pdo,
    "SELECT id, start_time, end_time, leader_id, backpack_id, protocol_id, medics,
            b_leader_id, b_backpack_id, b_protocol_id, b_medics
     FROM shifts"
);
$events = [];

if ($repeatWeekStart) {
    $repeatWeekEnd = (new DateTimeImmutable($repeatWeekStart))->modify('+7 days')->format('Y-m-d');
    $events[] = [
        "id" => "repeat-template-week",
        "title" => "Vorlagenwoche",
        "start" => $repeatWeekStart,
        "end" => $repeatWeekEnd,
        "allDay" => true,
        "display" => "background",
        "classNames" => ["repeat-template-week"],
        "extendedProps" => ["kind" => "repeat_template"]
    ];
    $events[] = [
        "id" => "repeat-template-label",
        "title" => "Vorlagenwoche",
        "start" => $repeatWeekStart,
        "end" => $repeatWeekEnd,
        "allDay" => true,
        "classNames" => ["repeat-template-label"],
        "extendedProps" => ["kind" => "repeat_template"]
    ];
}

foreach ($shifts as $shift) {
    $classNames = [];
    if ($highlightOwnShifts && calendar_shift_has_user($shift, $currentUserId)) {
        $classNames[] = "own-shift-event";
    }

    $events[] = [
        "id"    => $shift['id'],
        "title" => "Shift #" . $shift['id'],
        "start" => $shift['start_time'],
        "end"   => $shift['end_time'],
        "classNames" => $classNames,
        "extendedProps" => ["kind" => "shift"]
    ];
}

$specialDays = db_query($pdo, "SELECT id, name, type, starts_on, ends_on FROM calendar_special_days ORDER BY starts_on, name");
foreach ($specialDays as $day) {
    $end = new DateTime((string)$day['ends_on']);
    $end->modify('+1 day');
    $type = (string)$day['type'];
    $events[] = [
        "id" => "special-" . $day['id'],
        "title" => ($type === 'feiertag' ? "Feiertag: " : "Ferien: ") . $day['name'],
        "start" => $day['starts_on'],
        "end" => $end->format('Y-m-d'),
        "allDay" => true,
        "display" => "background",
        "backgroundColor" => $type === 'feiertag' ? "#fff0ef" : "#eaf0ff",
        "borderColor" => $type === 'feiertag' ? "#b42318" : "#2856b8",
        "extendedProps" => ["kind" => "special_day", "type" => $type]
    ];
    $events[] = [
        "id" => "special-label-" . $day['id'],
        "title" => ($type === 'feiertag' ? "Feiertag: " : "Ferien: ") . $day['name'],
        "start" => $day['starts_on'],
        "end" => $end->format('Y-m-d'),
        "allDay" => true,
        "classNames" => [$type === 'feiertag' ? "holiday-event" : "vacation-event"],
        "extendedProps" => ["kind" => "special_day", "type" => $type]
    ];
}
?>

<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Schichtkalender</title>
    <link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/calendar.css">
    <?php $GLOBALS['APP_STYLES_LOADED'] = true; ?>
</head>
<body>
<?php require_once __DIR__ . '/../php/header.php'; ?>

<main class="app-page calendar-page">
    <div class="page-head">
        <div>
            <h1>Schichtkalender</h1>
            <p class="muted">Schichten ansehen, Details prüfen und Besetzungen bearbeiten.</p>
        </div>
        <?php if ($canEdit): ?>
            <a class="button" href="create_shift.php">Neue Schicht erstellen</a>
        <?php endif; ?>
    </div>

    <?php if ($successMessage !== ''): ?>
        <div class="message"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($errorMessage !== ''): ?>
        <div class="error"><?= $errorMessage ?></div>
    <?php endif; ?>

    <?php if ($canEdit): ?>
        <section class="panel repeat-week-panel" aria-labelledby="repeat-week-title">
            <div>
                <h2 id="repeat-week-title">Automatische Wochen-Wiederholung</h2>
                <p class="muted">Ausgewählte Vorlagenwoche: <strong><?= h(calendar_repeat_week_label($repeatWeekStart)) ?></strong></p>
                <p class="muted">Ab Donnerstag wird diese Woche automatisch in die kommende Woche geklont.</p>
            </div>
            <form method="POST" id="repeatWeekForm" class="repeat-week-form">
                <input type="hidden" name="action" id="repeat_week_action" value="save_repeat_week">
                <input type="hidden" name="week_start" id="repeat_week_start" value="<?= h($repeatWeekStart ?? date('Y-m-d')) ?>">
                <span class="visible-week-label" id="visibleWeekLabel"></span>
                <button type="submit" id="repeatWeekButton">Angezeigte Woche als Vorlage speichern</button>
            </form>
        </section>
    <?php endif; ?>

    <div id="calendar" class="calendar-shell"></div>

    <?php if ($canEdit): ?>
        <details class="panel section compact-import">
            <summary>Ferien / Feiertage als ICS importieren</summary>
            <p class="muted">ICS-Dateien aus Kalendern oder Ferien-Portalen werden als ganztägige Einträge gespeichert.</p>
            <form method="POST" enctype="multipart/form-data" class="toolbar">
                <input type="hidden" name="action" value="import_calendar_ics">
                <select name="calendar_type" required>
                    <option value="ferien">Ferien</option>
                    <option value="feiertag">Feiertag</option>
                </select>
                <input type="file" name="calendar_ics" accept=".ics,text/calendar" required>
                <button type="submit">ICS importieren</button>
                <span></span>
                <span></span>
            </form>
        </details>
    <?php endif; ?>

<div id="shiftModal" class="modal">
    <div class="modal-content">
        <span class="close">&times;</span>
        <div id="detailsView">
            <h3>Schichtdetails</h3>
            <div id="modalContent"><p>Lade...</p></div>
            <?php if ($canEdit): ?>
                <div class="modal-actions">
                    <button id="deleteShiftDetailsBtn" type="button" class="danger">Schicht löschen</button>
                    <button id="editShiftBtn" type="button">Schicht bearbeiten</button>
                </div>
            <?php endif; ?>
        </div>
        <div id="editView" style="display: none;">
            <h3>Schicht bearbeiten</h3>
            <form id="editShiftForm" class="calendar-edit-form">
                <input type="hidden" id="editShiftId" name="shift_id">
                <div class="edit-time-grid">
                    <div class="edit-time-item"><label for="editStartTime">Start</label> <input type="datetime-local" id="editStartTime" name="start_time" required></div>
                    <div class="edit-time-item"><label for="editEndTime">Ende</label> <input type="datetime-local" id="editEndTime" name="end_time" required></div>
                </div>
                <div class="shift-role-grid">
                <div class="shift-role-panel">
                <h4>Hauptbesetzung</h4>
                <div class="form-group"><label>Einsatzleiter:</label> <select id="leader_id" name="leader_id"></select></div>
                <div class="form-group"><label>Rucksackträger:</label> <select id="backpack_id" name="backpack_id"></select></div>
                <div class="form-group"><label>Protokoll:</label> <select id="protocol_id" name="protocol_id"></select></div>
                <div class="form-group">
                    <label>Sanitäter:</label>
                    <div id="medics-container" class="dynamic-container"></div>
                    <button type="button" id="add-medic" class="small-btn">+ Sanitäter hinzufügen</button>
                </div>
                </div>
                <div class="shift-role-panel">
                <h4>Backup</h4>
                <div class="form-group"><label>B Einsatzleiter:</label> <select id="b_leader_id" name="b_leader_id"></select></div>
                <div class="form-group"><label>B Rucksackträger:</label> <select id="b_backpack_id" name="b_backpack_id"></select></div>
                <div class="form-group"><label>B Protokoll:</label> <select id="b_protocol_id" name="b_protocol_id"></select></div>
                <div class="form-group">
                    <label>B Sanitäter:</label>
                    <div id="b-medics-container" class="dynamic-container"></div>
                    <button type="button" id="add-b-medic" class="small-btn">+ B Sanitäter hinzufügen</button>
                </div>
                </div>
                </div>
                <div id="editFormFeedback" class="error-msg"></div>
                <div class="modal-actions">
                    <button type="button" id="deleteShiftEditBtn" class="danger">Löschen</button>
                    <button type="button" id="cancelEditBtn" class="cancel">Abbrechen</button>
                    <button type="submit" id="saveShiftBtn">Änderungen speichern</button>
                </div>
            </form>
        </div>
    </div>
</div>

</main>

<script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/locales-all.global.min.js"></script>
<script>
    // Global storage for users by tag ID
    const usersByTag = {};
    let userDataReady = false;

    // Fetch users for required tags (2=Sanitäter, 3=Protokoll, 4=Rucksackträger, 5=Einsatzleiter)
    const requiredTags = [2,3,4,5];
    Promise.all(requiredTags.map(tagId => 
        fetch(`get_role_users.php?tag_id=${tagId}`)
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    usersByTag[tagId] = data.users;
                    console.log(`Loaded ${data.users.length} users for tag ${tagId}`);
                } else {
                    console.error(`Failed to load tag ${tagId}:`, data.error);
                    usersByTag[tagId] = [];
                }
            })
            .catch(err => console.error(`Error fetching tag ${tagId}:`, err))
    )).then(() => {
        userDataReady = true;
        console.log('All user data ready', usersByTag);
        setupDynamicMedics(); // Initialize + buttons after data ready
    });

    // --- Helper functions for dynamic medics dropdowns ---
    function clearContainer(containerId) {
        const container = document.getElementById(containerId);
        if (container) container.innerHTML = '';
    }

    function createMedicDropdown(selectedId, container, namePrefix, index) {
        const div = document.createElement('div');
        div.className = 'medic-item';
        div.dataset.index = index;
        
        const select = document.createElement('select');
        select.name = `${namePrefix}[${index}]`;
        select.className = 'medic-select';
        
        const users = usersByTag[2] || [];
        const noneOpt = document.createElement('option');
        noneOpt.value = '';
        noneOpt.textContent = '- Keine Auswahl -';
        select.appendChild(noneOpt);
        users.forEach(u => {
            const opt = document.createElement('option');
            opt.value = u.id;
            opt.textContent = u.name;
            if (selectedId && u.id == selectedId) opt.selected = true;
            select.appendChild(opt);
        });
        
        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.textContent = '✖';
        removeBtn.className = 'remove-medic';
        removeBtn.onclick = function() { div.remove(); };
        
        div.appendChild(select);
        div.appendChild(removeBtn);
        container.appendChild(div);
    }

    function buildMedicContainer(containerId, selectedIds, namePrefix) {
        const container = document.getElementById(containerId);
        if (!container) return;
        clearContainer(containerId);
        if (!selectedIds || selectedIds.length === 0) {
            // Ein leeres Dropdown anzeigen
            createMedicDropdown(null, container, namePrefix, 0);
        } else {
            selectedIds.forEach((id, idx) => {
                createMedicDropdown(id, container, namePrefix, idx);
            });
        }
    }

    function collectMedicIds(containerId) {
        const container = document.getElementById(containerId);
        if (!container) return [];
        const selects = container.querySelectorAll('.medic-select');
        const ids = [];
        selects.forEach(select => {
            const val = parseInt(select.value);
            if (!isNaN(val) && val > 0) ids.push(val);
        });
        return ids;
    }

    function setupDynamicMedics() {
        const addMedicBtn = document.getElementById('add-medic');
        const addBMedicBtn = document.getElementById('add-b-medic');
        
        function addMedicToContainer(containerId, namePrefix) {
            const container = document.getElementById(containerId);
            if (!container) return;
            const currentCount = container.children.length;
            createMedicDropdown(null, container, namePrefix, currentCount);
        }
        
        if (addMedicBtn) {
            addMedicBtn.addEventListener('click', () => addMedicToContainer('medics-container', 'medics'));
        }
        if (addBMedicBtn) {
            addBMedicBtn.addEventListener('click', () => addMedicToContainer('b-medics-container', 'b_medics'));
        }
    }

    // --- Standard populate for single selects ---
    function populateSelect(selectEl, tagId, selectedId = null) {
        const users = usersByTag[tagId] || [];
        selectEl.innerHTML = '<option value="">- Keine Auswahl -</option>';
        users.forEach(u => {
            const opt = document.createElement('option');
            opt.value = u.id;
            opt.textContent = u.name;
            if (selectedId && u.id == selectedId) opt.selected = true;
            selectEl.appendChild(opt);
        });
        console.log(`Populated select for tag ${tagId} with ${users.length} options`);
    }

    const modal = document.getElementById('shiftModal');
    const modalContent = document.getElementById('modalContent');
    const closeBtn = document.querySelector('.close');
    const detailsView = document.getElementById('detailsView');
    const editView = document.getElementById('editView');
    const editShiftBtn = document.getElementById('editShiftBtn');
    const deleteShiftDetailsBtn = document.getElementById('deleteShiftDetailsBtn');
    const deleteShiftEditBtn = document.getElementById('deleteShiftEditBtn');
    const cancelEditBtn = document.getElementById('cancelEditBtn');
    const editForm = document.getElementById('editShiftForm');
    let currentShiftId = null;
    document.getElementById('saveShiftBtn')?.replaceChildren(document.createTextNode('\u00c4nderungen speichern'));
    const selectedRepeatWeekStart = <?= json_encode($repeatWeekStart); ?>;
    const deDateTimeFormatter = new Intl.DateTimeFormat('de-DE', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false
    });

    function closeModal() { modal.style.display = 'none'; }
    closeBtn.onclick = closeModal;
    window.onclick = e => { if (e.target == modal) closeModal(); };

    function formatDateTime(value) {
        const date = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? value : deDateTimeFormatter.format(date);
    }

    function localIsoDate(date) {
        const pad = number => String(number).padStart(2, '0');
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
    }

    function weekStartIso(date) {
        const copy = new Date(date.getFullYear(), date.getMonth(), date.getDate());
        const offset = (copy.getDay() + 6) % 7;
        copy.setDate(copy.getDate() - offset);
        return localIsoDate(copy);
    }

    function formatWeekRange(weekStart) {
        const [year, month, day] = weekStart.split('-').map(Number);
        const start = new Date(year, month - 1, day);
        const end = new Date(year, month - 1, day + 6);
        const formatter = new Intl.DateTimeFormat('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' });
        return `${formatter.format(start)} - ${formatter.format(end)}`;
    }

    function updateRepeatWeekForm(date) {
        const input = document.getElementById('repeat_week_start');
        const action = document.getElementById('repeat_week_action');
        const button = document.getElementById('repeatWeekButton');
        const label = document.getElementById('visibleWeekLabel');
        if (!input || !action || !button || !label) return;

        const weekStart = weekStartIso(date);
        input.value = weekStart;
        label.textContent = `Angezeigte Woche: ${formatWeekRange(weekStart)}`;
        const isTemplateWeek = selectedRepeatWeekStart && weekStart === selectedRepeatWeekStart;
        action.value = isTemplateWeek ? 'clear_repeat_week' : 'save_repeat_week';
        button.textContent = isTemplateWeek
            ? 'Vorlagenwoche entfernen'
            : 'Angezeigte Woche als Vorlage speichern';
    }

    function toDateTimeLocal(value) {
        if (!value) return '';
        const date = new Date(String(value).replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) return '';
        const pad = number => String(number).padStart(2, '0');
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
    }

    // Wait for user data then load edit form
    function loadEditForm(shiftId) {
        console.log('loadEditForm called for shift', shiftId);
        if (!userDataReady) {
            console.log('User data not ready, waiting...');
            setTimeout(() => loadEditForm(shiftId), 200);
            return;
        }
        fetch(`get_shift_for_edit.php?id=${shiftId}`)
            .then(r => r.json())
            .then(data => {
                if (data.error) {
                    document.getElementById('editFormFeedback').innerText = data.error;
                    console.error('Error loading shift for edit:', data.error);
                    return;
                }
                const s = data.data;
                console.log('Shift data loaded for edit', s);
                document.getElementById('editShiftId').value = s.id;
                document.getElementById('editStartTime').value = toDateTimeLocal(s.start_time);
                document.getElementById('editEndTime').value = toDateTimeLocal(s.end_time);

                populateSelect(document.getElementById('leader_id'), 5, s.leader_id);
                populateSelect(document.getElementById('backpack_id'), 4, s.backpack_id);
                populateSelect(document.getElementById('protocol_id'), 3, s.protocol_id);
                populateSelect(document.getElementById('b_leader_id'), 5, s.b_leader_id);
                populateSelect(document.getElementById('b_backpack_id'), 4, s.b_backpack_id);
                populateSelect(document.getElementById('b_protocol_id'), 3, s.b_protocol_id);

                // Dynamische Medics-Container
                buildMedicContainer('medics-container', s.medics, 'medics');
                buildMedicContainer('b-medics-container', s.b_medics, 'b_medics');

                detailsView.style.display = 'none';
                editView.style.display = 'block';
                console.log('Edit view shown');
            })
            .catch(err => {
                console.error('Fetch error in loadEditForm:', err);
                document.getElementById('editFormFeedback').innerText = err.message;
            });
    }

    function cancelEdit() {
        editView.style.display = 'none';
        detailsView.style.display = 'block';
        if (currentShiftId) {
            // Refresh details content
            fetch(`get_shift_details.php?id=${currentShiftId}`)
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        const s = data.data;
                        let html = `
                            <div class="shift-detail"><strong>ID:</strong> <span>${s.id}</span></div>
                            <div class="shift-detail"><strong>Schichtbeginn:</strong> <span>${formatDateTime(s.start_time)}</span></div>
                            <div class="shift-detail"><strong>Schichtende:</strong> <span>${formatDateTime(s.end_time)}</span></div>
                            <hr>
                            <div class="shift-detail"><strong>Einsatzleiter:</strong> <span>${s.leader_id ?? '—'}</span></div>
                            <div class="shift-detail"><strong>Rucksackträger:</strong> <span>${s.backpack_id ?? '—'}</span></div>
                            <div class="shift-detail"><strong>Protokoll:</strong> <span>${s.protocol_id ?? '—'}</span></div>
                            <div class="shift-detail"><strong>Sanitäter:</strong> <span>${s.medics_display || '—'}</span></div>
                            <hr>
                            <h3>Ersatzpersonen</h3>
                            <div class="shift-detail"><strong>Einsatzleiter:</strong> <span>${s.b_leader_id ?? '—'}</span></div>
                            <div class="shift-detail"><strong>Rucksackträger:</strong> <span>${s.b_backpack_id ?? '—'}</span></div>
                            <div class="shift-detail"><strong>Protokoll:</strong> <span>${s.b_protocol_id ?? '—'}</span></div>
                            <div class="shift-detail"><strong>Sanitäter:</strong> <span>${s.b_medics_display || '—'}</span></div>
                        `;
                        modalContent.innerHTML = html;
                    }
                });
        }
    }

    editForm.addEventListener('submit', function(e) {
        e.preventDefault();
        const shiftId = document.getElementById('editShiftId').value;
        const formData = new URLSearchParams();
        formData.append('shift_id', shiftId);
        formData.append('start_time', document.getElementById('editStartTime').value);
        formData.append('end_time', document.getElementById('editEndTime').value);
        formData.append('leader_id', document.getElementById('leader_id').value);
        formData.append('backpack_id', document.getElementById('backpack_id').value);
        formData.append('protocol_id', document.getElementById('protocol_id').value);
        formData.append('b_leader_id', document.getElementById('b_leader_id').value);
        formData.append('b_backpack_id', document.getElementById('b_backpack_id').value);
        formData.append('b_protocol_id', document.getElementById('b_protocol_id').value);
        
        // Sammle dynamische Medic-IDs
        const medicsIds = collectMedicIds('medics-container');
        const bMedicsIds = collectMedicIds('b-medics-container');
        formData.append('medics', JSON.stringify(medicsIds));
        formData.append('b_medics', JSON.stringify(bMedicsIds));

        fetch('update_shift.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: formData
        })
        .then(r => r.json())
        .then(res => {
            const feedback = document.getElementById('editFormFeedback');
            if (res.success) {
                feedback.className = 'success-msg';
                feedback.innerText = 'Schicht gespeichert.';
                if (window.calendar) {
                    const event = window.calendar.getEventById(String(shiftId));
                    if (event) {
                        event.setStart(res.data.start_time);
                        event.setEnd(res.data.end_time);
                    }
                }
                setTimeout(() => {
                    closeModal();
                    editView.style.display = 'none';
                    detailsView.style.display = 'block';
                    feedback.innerText = '';
                }, 1000);
            } else {
                feedback.className = 'error-msg';
                feedback.innerText = res.error || 'Speichern fehlgeschlagen.';
            }
        })
        .catch(err => {
            document.getElementById('editFormFeedback').innerText = err.message;
        });
    });

    function deleteCurrentShift() {
        if (!currentShiftId) return;
        if (!confirm(`Schicht #${currentShiftId} wirklich löschen?`)) return;

        const formData = new URLSearchParams();
        formData.append('shift_id', currentShiftId);

        fetch('delete_shift.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: formData
        })
        .then(r => r.json())
        .then(res => {
            const feedback = document.getElementById('editFormFeedback');
            if (res.success) {
                const event = window.calendar?.getEventById(String(currentShiftId));
                if (event) event.remove();
                closeModal();
                currentShiftId = null;
                if (feedback) feedback.innerText = '';
            } else {
                if (feedback) {
                    feedback.className = 'error-msg';
                    feedback.innerText = res.error || 'Löschen fehlgeschlagen.';
                } else {
                    alert(res.error || 'Löschen fehlgeschlagen.');
                }
            }
        })
        .catch(err => alert(err.message));
    }

    deleteShiftDetailsBtn?.addEventListener('click', deleteCurrentShift);
    deleteShiftEditBtn?.addEventListener('click', deleteCurrentShift);

    if (cancelEditBtn) cancelEditBtn.addEventListener('click', cancelEdit);

    document.addEventListener('DOMContentLoaded', function () {
        const calendarEl = document.getElementById('calendar');
        const calendar = new FullCalendar.Calendar(calendarEl, {
            initialView: 'timeGridWeek',
            locale: 'de',
            firstDay: 1,
            slotMinTime: "00:00:00",
            slotMaxTime: "24:00:00",
            slotDuration: "00:30:00",
            slotLabelFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
            eventTimeFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
            dayHeaderFormat: { weekday: 'short', day: '2-digit', month: '2-digit' },
            titleFormat: { year: 'numeric', month: 'long', day: 'numeric' },
            buttonText: { today: 'Heute' },
            allDaySlot: true,
            nowIndicator: true,
            headerToolbar: { left: 'prev,next today', center: 'title', right: '' },
            events: <?php echo json_encode($events); ?>,
            datesSet: function(info) {
                updateRepeatWeekForm(info.start);
            },
            dateClick: function(info) {
                updateRepeatWeekForm(info.date);
            },
            eventClick: function(info) {
                if (info.event.extendedProps.kind !== 'shift') {
                    return;
                }
                currentShiftId = info.event.id;
                modalContent.innerHTML = '<p>Schichtdaten werden geladen...</p>';
                detailsView.style.display = 'block';
                editView.style.display = 'none';
                modal.style.display = 'block';

                fetch(`get_shift_details.php?id=${currentShiftId}`)
                    .then(response => response.json())
                    .then(data => {
                        if (data.error) {
                            modalContent.innerHTML = `<p style="color:#ff8888;">Fehler: ${data.error}</p>`;
                            return;
                        }
                        if (data.success) {
                            const s = data.data;
                            const startTime = formatDateTime(s.start_time);
                            const endTime = formatDateTime(s.end_time);
                            let html = `
                                <div class="shift-detail"><strong>ID:</strong> <span>${s.id}</span></div>
                                <div class="shift-detail"><strong>Schichtbeginn:</strong> <span>${startTime}</span></div>
                                <div class="shift-detail"><strong>Schichtende:</strong> <span>${endTime}</span></div>
                                <hr>
                                <div class="shift-detail"><strong>Einsatzleiter:</strong> <span>${s.leader_id ?? '—'}</span></div>
                                <div class="shift-detail"><strong>Rucksackträger:</strong> <span>${s.backpack_id ?? '—'}</span></div>
                                <div class="shift-detail"><strong>Protokoll:</strong> <span>${s.protocol_id ?? '—'}</span></div>
                                <div class="shift-detail"><strong>Sanitäter:</strong> <span>${s.medics_display || '—'}</span></div>
                                <hr>
                                <h3>Ersatzpersonen</h3>
                                <div class="shift-detail"><strong>Einsatzleiter:</strong> <span>${s.b_leader_id ?? '—'}</span></div>
                                <div class="shift-detail"><strong>Rucksackträger:</strong> <span>${s.b_backpack_id ?? '—'}</span></div>
                                <div class="shift-detail"><strong>Protokoll:</strong> <span>${s.b_protocol_id ?? '—'}</span></div>
                                <div class="shift-detail"><strong>Sanitäter:</strong> <span>${s.b_medics_display || '—'}</span></div>
                            `;
                            modalContent.innerHTML = html;
                        } else {
                            modalContent.innerHTML = '<p>Unerwartete Antwort vom Server.</p>';
                        }
                    })
                    .catch(err => {
                        modalContent.innerHTML = `<p style="color:#ff8888;">Fehler: ${err.message}</p>`;
                    });
            }
        });
        calendar.render();
        window.calendar = calendar;

        // Attach edit button listener (button exists only if canEdit)
        if (editShiftBtn) {
            editShiftBtn.addEventListener('click', function() {
                console.log('Edit button clicked, currentShiftId =', currentShiftId);
                if (currentShiftId) loadEditForm(currentShiftId);
                else console.warn('No currentShiftId set');
            });
        } else {
            console.log('Edit button not present (canEdit false)');
        }
    });
</script>

</body>
</html>
