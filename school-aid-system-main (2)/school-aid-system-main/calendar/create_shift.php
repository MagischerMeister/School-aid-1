<?php
require_once __DIR__ . "/../php/core/core.php";
require_once __DIR__ . "/shift_availability.php";
if(!is_logged_in()){
    exit();
}
if($_SESSION['role'] != 2){
    exit();
}
?>

<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes, viewport-fit=cover">
    <title>Neue Schicht erstellen</title>
    <link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/calendar.css">
    <?php $GLOBALS['APP_STYLES_LOADED'] = true; ?>
</head>
<body>
<?php require_once __DIR__ . '/../php/header.php'; ?>

<main class="app-page shift-create-page">
<div class="create-container">
    <a href="index.php" class="back-link">Zurück zum Kalender</a>
    <h1>Neue Schicht erstellen</h1>
    <div class="subhead">Rollen zuweisen. Jede Person kann pro Schicht nur einmal verwendet werden.</div>

    <?php
    require_once __DIR__ . '/../php/core/db_connection.php';
    require_once __DIR__ . '/../php/core/core.php';

    $errorMessage = null;
    $successMessage = null;
    $startFormatted = null;
    $endFormatted = null;
    $defaultStartTime = (new DateTime('today 08:00'))->format('Y-m-d\TH:i');
    $defaultEndTime = (new DateTime('today 16:15'))->format('Y-m-d\TH:i');

    function nullIfEmpty($value) {
        return ($value === '' || $value === null) ? null : (int)$value;
    }

    function insert_shift(PDO $pdo, array $data): int {
        $sql = "INSERT INTO shifts
                (start_time, end_time, leader_id, backpack_id, protocol_id, medics,
                 b_leader_id, b_backpack_id, b_protocol_id, b_medics)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $data['start_time'],
            $data['end_time'],
            $data['leader_id'],
            $data['backpack_id'],
            $data['protocol_id'],
            $data['medics'],
            $data['b_leader_id'],
            $data['b_backpack_id'],
            $data['b_protocol_id'],
            $data['b_medics'],
        ]);

        return (int)$pdo->lastInsertId();
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $start_time = trim($_POST['start_time'] ?? '');
        $end_time   = trim($_POST['end_time'] ?? '');

        if (empty($start_time) || empty($end_time)) {
            $errorMessage = "Start und Ende sind erforderlich.";
        } else {
            try {
                $startDateTime = new DateTime($start_time);
                $endDateTime   = new DateTime($end_time);
                $startFormatted = $startDateTime->format('Y-m-d H:i:s');
                $endFormatted   = $endDateTime->format('Y-m-d H:i:s');
                if ($startDateTime >= $endDateTime) {
                    $errorMessage = "Das Ende muss nach dem Start liegen.";
                }
            } catch (Exception $e) {
                $errorMessage = "Ungültiges Datums- oder Zeitformat.";
            }
        }

        $leader_id      = nullIfEmpty($_POST['leader_id'] ?? null);
        $backpack_id    = nullIfEmpty($_POST['backpack_id'] ?? null);
        $protocol_id    = nullIfEmpty($_POST['protocol_id'] ?? null);
        $b_leader_id    = nullIfEmpty($_POST['b_leader_id'] ?? null);
        $b_backpack_id  = nullIfEmpty($_POST['b_backpack_id'] ?? null);
        $b_protocol_id  = nullIfEmpty($_POST['b_protocol_id'] ?? null);
        $medics = calendar_normalise_user_ids($_POST['medics'] ?? '[]');
        $bMedics = calendar_normalise_user_ids($_POST['b_medics'] ?? '[]');
        $medicsJsonFinal = json_encode($medics);
        $bMedicsJsonFinal = json_encode($bMedics);

        $assignment = [
            'leader_id' => $leader_id,
            'backpack_id' => $backpack_id,
            'protocol_id' => $protocol_id,
            'medics' => $medics,
            'b_leader_id' => $b_leader_id,
            'b_backpack_id' => $b_backpack_id,
            'b_protocol_id' => $b_protocol_id,
            'b_medics' => $bMedics,
        ];

        if (empty($errorMessage) && !empty(calendar_duplicate_assignment_ids($assignment))) {
            $errorMessage = "Jede Person kann pro Schicht nur einmal zugewiesen werden.";
        }

        if (empty($errorMessage)) {
            $assignedUserIds = calendar_assignment_user_ids($assignment);
            $conflicts = !empty($assignedUserIds)
                ? calendar_absence_overlaps($pdo, $startFormatted, $endFormatted, $assignedUserIds)
                : [];
            if (!empty($conflicts)) {
                $errorMessage = calendar_absence_conflict_message($conflicts);
            }
        }

        if (empty($errorMessage)) {
            try {
                $newId = insert_shift($pdo, [
                    'start_time' => $startFormatted,
                    'end_time' => $endFormatted,
                    'leader_id' => $leader_id,
                    'backpack_id' => $backpack_id,
                    'protocol_id' => $protocol_id,
                    'medics' => $medicsJsonFinal,
                    'b_leader_id' => $b_leader_id,
                    'b_backpack_id' => $b_backpack_id,
                    'b_protocol_id' => $b_protocol_id,
                    'b_medics' => $bMedicsJsonFinal,
                ]);
                $successMessage = "Schicht #{$newId} wurde erstellt. Weiterleitung...";
                echo '<meta http-equiv="refresh" content="1.5;url=index.php?created=' . $newId . '">';
            } catch (Exception $e) {
                $errorMessage = "Datenbankfehler: " . $e->getMessage();
            }
        }
    }
    ?>

    <?php if ($errorMessage): ?>
        <div class="alert alert-error"><?= htmlspecialchars($errorMessage) ?></div>
    <?php endif; ?>
    <?php if ($successMessage && !$errorMessage): ?>
        <div class="alert alert-success"><?= htmlspecialchars($successMessage) ?></div>
    <?php endif; ?>

    <form method="POST" id="createShiftForm" action="">
        <div class="section-card">
            <h3>Zeitraum</h3>
            <div class="form-group">
                <label>Start *</label>
                <input type="datetime-local" name="start_time" id="start_time" required value="<?= htmlspecialchars($_POST['start_time'] ?? $defaultStartTime) ?>">
            </div>
            <div class="form-group">
                <label>Ende *</label>
                <input type="datetime-local" name="end_time" id="end_time" required value="<?= htmlspecialchars($_POST['end_time'] ?? $defaultEndTime) ?>">
            </div>
        </div>

        <div class="form-grid">
            <div class="form-col">
                <div class="section-card">
                    <h3>Hauptbesetzung</h3>
                    <div class="form-group"><label>Einsatzleiter (Tag 5)</label><select id="leader_id" name="leader_id"><option value="">- Keine Auswahl -</option></select></div>
                    <div class="form-group"><label>Rucksackträger (Tag 4)</label><select id="backpack_id" name="backpack_id"><option value="">- Keine Auswahl -</option></select></div>
                    <div class="form-group"><label>Protokoll (Tag 3)</label><select id="protocol_id" name="protocol_id"><option value="">- Keine Auswahl -</option></select></div>
                    <div class="form-group">
                        <label>Sanitäter (Tag 2)</label>
                        <div id="medics-container" class="dynamic-container"></div>
                        <button type="button" id="add-medic" class="small-btn">+ Sanitäter hinzufügen</button>
                    </div>
                </div>
            </div>
            <div class="form-col">
                <div class="section-card">
                    <h3>Backup / Ersatz</h3>
                    <div class="form-group"><label>B Einsatzleiter (Tag 5)</label><select id="b_leader_id" name="b_leader_id"><option value="">- Keine Auswahl -</option></select></div>
                    <div class="form-group"><label>B Rucksackträger (Tag 4)</label><select id="b_backpack_id" name="b_backpack_id"><option value="">- Keine Auswahl -</option></select></div>
                    <div class="form-group"><label>B Protokoll (Tag 3)</label><select id="b_protocol_id" name="b_protocol_id"><option value="">- Keine Auswahl -</option></select></div>
                    <div class="form-group">
                        <label>B Sanitäter (Tag 2)</label>
                        <div id="b-medics-container" class="dynamic-container"></div>
                        <button type="button" id="add-b-medic" class="small-btn">+ B Sanitäter hinzufügen</button>
                    </div>
                </div>
            </div>
        </div>

        <input type="hidden" name="medics" id="medicsJsonInput" value="[]">
        <input type="hidden" name="b_medics" id="bMedicsJsonInput" value="[]">

        <div id="uniquenessWarning" class="duplicate-warning" style="display: none;">Doppelte Person erkannt. Jede Person kann pro Schicht nur einmal zugewiesen werden.</div>
        <div id="availabilityWarning" class="availability-warning" style="display: none;">Eine ausgewählte Person ist in diesem Zeitraum abwesend.</div>
        <div class="action-buttons">
            <button type="button" class="secondary" onclick="window.location.href='index.php'">Abbrechen</button>
            <button type="submit" class="primary" id="submitBtn">Schicht erstellen</button>
        </div>
        <div class="info-note">Leere Felder werden ignoriert. Abwesende Personen sind für den gewählten Zeitraum gesperrt.</div>
    </form>
</div>

</main>

<script>
    const usersByTag = {};
    const requiredTags = [2, 3, 4, 5];
    const roleSelects = [
        ['leader_id', 5],
        ['backpack_id', 4],
        ['protocol_id', 3],
        ['b_leader_id', 5],
        ['b_backpack_id', 4],
        ['b_protocol_id', 3]
    ];
    const initialSelections = <?= json_encode([
        'leader_id' => $_POST['leader_id'] ?? '',
        'backpack_id' => $_POST['backpack_id'] ?? '',
        'protocol_id' => $_POST['protocol_id'] ?? '',
        'b_leader_id' => $_POST['b_leader_id'] ?? '',
        'b_backpack_id' => $_POST['b_backpack_id'] ?? '',
        'b_protocol_id' => $_POST['b_protocol_id'] ?? '',
        'medics' => calendar_normalise_user_ids($_POST['medics'] ?? '[]'),
        'b_medics' => calendar_normalise_user_ids($_POST['b_medics'] ?? '[]'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

    let userDataReady = false;
    let availabilityLoadId = 0;
    let availabilityTimer = null;

    function dateTimeParam(value) {
        return value ? value.trim() : '';
    }

    function availabilityQuery() {
        const startVal = dateTimeParam(document.getElementById('start_time')?.value || '');
        const endVal = dateTimeParam(document.getElementById('end_time')?.value || '');

        if (!startVal || !endVal || new Date(startVal) >= new Date(endVal)) {
            return '';
        }

        return `&start_time=${encodeURIComponent(startVal)}&end_time=${encodeURIComponent(endVal)}`;
    }

    function loadUsersForCurrentTimes() {
        const token = ++availabilityLoadId;
        const query = availabilityQuery();

        return Promise.all(requiredTags.map(tagId =>
            fetch(`get_role_users.php?tag_id=${tagId}${query}`)
                .then(r => r.json())
                .then(data => {
                    usersByTag[tagId] = data.success ? data.users : [];
                })
                .catch(() => {
                    usersByTag[tagId] = [];
                })
        )).then(() => {
            if (token !== availabilityLoadId) return false;
            userDataReady = true;
            return true;
        });
    }

    function formatDateLabel(value) {
        if (!value) return '';
        const date = new Date(String(value).replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) return value;
        return date.toLocaleString('de-DE', {
            day: '2-digit',
            month: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    function userOptionText(user) {
        if (!user.unavailable) return user.name;
        const start = formatDateLabel(user.absence_start);
        const end = formatDateLabel(user.absence_end);
        return `${user.name} (abwesend${start && end ? ` ${start} - ${end}` : ''})`;
    }

    function addUserOptions(selectEl, tagId, selectedVal = null) {
        const users = usersByTag[tagId] || [];
        selectEl.innerHTML = '<option value="">- Keine Auswahl -</option>';

        users.forEach(user => {
            const opt = document.createElement('option');
            opt.value = user.id;
            opt.textContent = userOptionText(user);
            opt.disabled = Boolean(user.unavailable);
            opt.dataset.unavailable = user.unavailable ? '1' : '0';
            opt.title = user.unavailable ? 'Diese Person ist im gewählten Zeitraum abwesend.' : '';
            if (selectedVal && String(user.id) === String(selectedVal)) opt.selected = true;
            selectEl.appendChild(opt);
        });

        updateSelectState(selectEl);
    }

    function populateSelect(selectEl, tagId, selectedVal = null) {
        if (!selectEl || !userDataReady) return;
        addUserOptions(selectEl, tagId, selectedVal);
    }

    function createMedicRow(container, preselectedId = null) {
        const div = document.createElement('div');
        div.className = 'medic-item';

        const select = document.createElement('select');
        select.className = 'medic-select-live';
        addUserOptions(select, 2, preselectedId);
        select.addEventListener('change', validateSelections);

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.textContent = '×';
        removeBtn.className = 'remove-medic';
        removeBtn.title = 'Sanitäter entfernen';
        removeBtn.setAttribute('aria-label', 'Sanitäter entfernen');
        removeBtn.addEventListener('click', () => {
            div.remove();
            validateSelections();
        });

        div.appendChild(select);
        div.appendChild(removeBtn);
        container.appendChild(div);
        return div;
    }

    function collectMedicIds(containerId) {
        return Array.from(document.querySelectorAll(`#${containerId} .medic-select-live`))
            .map(select => parseInt(select.value, 10))
            .filter(value => !Number.isNaN(value) && value > 0);
    }

    function buildMedicRows(containerId, selectedIds) {
        const container = document.getElementById(containerId);
        if (!container) return;
        container.innerHTML = '';

        const ids = selectedIds && selectedIds.length ? selectedIds : [null];
        ids.forEach(id => createMedicRow(container, id));
    }

    function captureSelections() {
        const selections = {
            medics: collectMedicIds('medics-container'),
            b_medics: collectMedicIds('b-medics-container')
        };

        roleSelects.forEach(([id]) => {
            selections[id] = document.getElementById(id)?.value || '';
        });

        return selections;
    }

    function applySelections(selections) {
        roleSelects.forEach(([id, tagId]) => {
            populateSelect(document.getElementById(id), tagId, selections[id]);
        });
        buildMedicRows('medics-container', selections.medics || []);
        buildMedicRows('b-medics-container', selections.b_medics || []);
        validateSelections();
    }

    function refreshAvailability() {
        const selections = captureSelections();
        loadUsersForCurrentTimes().then(loaded => {
            if (loaded) applySelections(selections);
        });
    }

    function scheduleAvailabilityRefresh() {
        clearTimeout(availabilityTimer);
        availabilityTimer = setTimeout(refreshAvailability, 300);
    }

    function attachAddButtons() {
        document.getElementById('add-medic')?.addEventListener('click', () => {
            createMedicRow(document.getElementById('medics-container'), null);
            validateSelections();
        });

        document.getElementById('add-b-medic')?.addEventListener('click', () => {
            createMedicRow(document.getElementById('b-medics-container'), null);
            validateSelections();
        });
    }

    function allAssignmentSelects() {
        return [
            ...roleSelects.map(([id]) => document.getElementById(id)),
            ...document.querySelectorAll('#medics-container .medic-select-live'),
            ...document.querySelectorAll('#b-medics-container .medic-select-live')
        ].filter(Boolean);
    }

    function selectedOption(select) {
        return select.options[select.selectedIndex] || null;
    }

    function hasUnavailableSelections() {
        return allAssignmentSelects().some(select => selectedOption(select)?.dataset.unavailable === '1');
    }

    function hasDuplicatesAmongSelected() {
        const values = allAssignmentSelects()
            .map(select => parseInt(select.value, 10))
            .filter(value => !Number.isNaN(value) && value > 0);

        return new Set(values).size !== values.length;
    }

    function updateSelectState(select) {
        const option = selectedOption(select);
        select.classList.toggle('is-unavailable', option?.dataset.unavailable === '1');
    }

    function highlightDuplicateFields() {
        const valueMap = new Map();
        const selects = allAssignmentSelects();

        selects.forEach(select => {
            select.classList.remove('is-duplicate');
            updateSelectState(select);

            const value = parseInt(select.value, 10);
            if (Number.isNaN(value) || value <= 0) return;
            if (!valueMap.has(value)) valueMap.set(value, []);
            valueMap.get(value).push(select);
        });

        valueMap.forEach(group => {
            if (group.length > 1) {
                group.forEach(select => select.classList.add('is-duplicate'));
            }
        });
    }

    function validateSelections() {
        const hasDuplicate = hasDuplicatesAmongSelected();
        const hasUnavailable = hasUnavailableSelections();
        const submitBtn = document.getElementById('submitBtn');
        const duplicateWarning = document.getElementById('uniquenessWarning');
        const availabilityWarning = document.getElementById('availabilityWarning');

        duplicateWarning.style.display = hasDuplicate ? 'block' : 'none';
        availabilityWarning.style.display = hasUnavailable ? 'block' : 'none';
        if (submitBtn) submitBtn.disabled = hasDuplicate || hasUnavailable;
        highlightDuplicateFields();
    }

    roleSelects.forEach(([id]) => {
        document.getElementById(id)?.addEventListener('change', validateSelections);
    });

    ['start_time', 'end_time'].forEach(id => {
        const input = document.getElementById(id);
        input?.addEventListener('input', scheduleAvailabilityRefresh);
        input?.addEventListener('change', scheduleAvailabilityRefresh);
    });

    attachAddButtons();

    const form = document.getElementById('createShiftForm');
    if (form) {
        form.addEventListener('submit', function(e) {
            const startVal = document.getElementById('start_time').value;
            const endVal = document.getElementById('end_time').value;

            if (!startVal || !endVal) {
                alert("Bitte Start und Ende setzen.");
                e.preventDefault();
                return false;
            }

            if (new Date(startVal) >= new Date(endVal)) {
                alert("Das Ende muss nach dem Start liegen.");
                e.preventDefault();
                return false;
            }

            if (hasDuplicatesAmongSelected()) {
                alert("Jede Person kann pro Schicht nur einmal zugewiesen werden. Bitte die doppelte Auswahl entfernen.");
                e.preventDefault();
                return false;
            }

            if (hasUnavailableSelections()) {
                alert("Mindestens eine ausgewählte Person ist in diesem Zeitraum abwesend.");
                e.preventDefault();
                return false;
            }

            document.getElementById('medicsJsonInput').value = JSON.stringify(collectMedicIds('medics-container'));
            document.getElementById('bMedicsJsonInput').value = JSON.stringify(collectMedicIds('b-medics-container'));
            return true;
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        loadUsersForCurrentTimes().then(loaded => {
            if (loaded) applySelections(initialSelections);
        });
    });
</script>
</body>
</html>
