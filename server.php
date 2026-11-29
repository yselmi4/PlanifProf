<?php
// server.php - Serveur d'application pour l'Institut Préparatoire aux Études d'Ingénieurs de Gabès (IPEIG Gabès)
// Architecture professionnelle et interface moderne SaaS

header('Content-Type: text/html; charset=UTF-8');

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
// Apache accepts PATH_INFO after index.php, including in a WAMP subdirectory.
$entry = PHP_SAPI === 'cli-server' ? '' : $_SERVER['SCRIPT_NAME'];
$assetBase = $entry ? rtrim(str_replace('\\', '/', dirname($entry)), '/') : '';
if ($entry) {
    $uri = isset($_SERVER['PATH_INFO']) ? $_SERVER['PATH_INFO'] : '/';
}


// 1. Fichiers statiques (JS, CSS, images)
$staticPath = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $uri);
if ($uri !== '/' && file_exists($staticPath) && !is_dir($staticPath)) {
    $ext = pathinfo($staticPath, PATHINFO_EXTENSION);
    $mimes = [
        'js'   => 'application/javascript',
        'css'  => 'text/css',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'svg'  => 'image/svg+xml',
        'json' => 'application/json',
    ];
    if (isset($mimes[$ext])) {
        header("Content-Type: {$mimes[$ext]}");
        readfile($staticPath);
        exit;
    }
}

$dbHost = '127.0.0.1';
$dbPort = '3306';
$dbName = 'bddipeig';
$dbUser = 'root';
$dbPass = '';

try {
    $pdo = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8", $dbUser, $dbPass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Exception $e) {
    http_response_code(503);
    exit("Planning indisponible. Vérifiez que MySQL est démarré dans WAMP.");
}

// 2. API : GET /emploi/board/{semestre_id}/{semaine} (Planning par Enseignant)
if (preg_match('#^/emploi/board/([0-9]+)/([0-9]+)$#', $uri, $matches) && $method === 'GET') {
    $semestre_id = (int)$matches[1];
    $semaine = (int)$matches[2];
    $jours = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];

    $stmtTeachers = $pdo->query("SELECT id, nom, prenom, photo FROM enseignant ORDER BY nom");
    $teachers = $stmtTeachers->fetchAll(PDO::FETCH_OBJ);

    $stmt = $pdo->prepare("
        SELECT e.id, e.idenseignant, e.jour, e.seance, e.salle, e.type,
               m.matiere, m.cours, m.td, m.tp, m.oral,
               cl.nom as classe, g.nom as groupe, f.acronyme as filiere
        FROM emploi_enseignant e
        JOIN matieres m ON m.id = e.idmatiere
        LEFT JOIN modules mo ON mo.id = m.module_id
        LEFT JOIN filiere f ON f.id = mo.id_filiere
        LEFT JOIN classe cl ON cl.id = e.idclasse
        LEFT JOIN groupe g ON g.id = e.idgroupe
        WHERE (mo.semestre_id = ? OR mo.semestre_id IS NULL) AND e.semaine = ?
    ");
    $stmt->execute([$semestre_id, $semaine]);
    $rows = $stmt->fetchAll(PDO::FETCH_OBJ);

    foreach ($rows as $r) {
        switch ($r->type) {
            case 'cours': $r->duree = (float)($r->cours ?: 2); break;
            case 'td':    $r->duree = (float)($r->td ?: 2);    break;
            case 'tp':    $r->duree = (float)($r->tp ?: 2);    break;
            case 'oral':  $r->duree = (float)($r->oral ?: 1);  break;
            default:      $r->duree = 2;
        }
    }

    $sessions = [];
    $teacherStats = [];
    $dayStats = [];

    foreach ($jours as $j) {
        $dayStats[$j] = ['seances' => 0, 'heures' => 0, 'enseignants' => []];
    }
    foreach ($teachers as $t) {
        $sessions[$t->id] = array_fill_keys($jours, []);
        $teacherStats[$t->id] = ['seances' => 0, 'heures' => 0];
    }

    foreach ($rows as $r) {
        if (!isset($sessions[$r->idenseignant])) continue;

        $sessions[$r->idenseignant][$r->jour][] = $r;

        $teacherStats[$r->idenseignant]['seances']++;
        $teacherStats[$r->idenseignant]['heures'] += $r->duree;

        $dayStats[$r->jour]['seances']++;
        $dayStats[$r->jour]['heures'] += $r->duree;
        $dayStats[$r->jour]['enseignants'][$r->idenseignant] = true;
    }

    foreach ($jours as $j) {
        $dayStats[$j]['enseignants'] = count($dayStats[$j]['enseignants']);
    }

    header('Content-Type: application/json');
    echo json_encode([
        'sessions'     => $sessions,
        'teacherStats' => $teacherStats,
        'dayStats'     => $dayStats,
    ]);
    exit;
}

// 3. API : GET /emploi/salles/data/{semestre_id}/{semaine} (Planning d'occupation des Salles)
if (preg_match('#^/emploi/salles/data/([0-9]+)/([0-9]+)$#', $uri, $matches) && $method === 'GET') {
    $semestre_id = (int)$matches[1];
    $semaine = (int)$matches[2];
    $jours = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];

    $stmtSalles = $pdo->query("SELECT id, nom, capacite FROM salle ORDER BY nom ASC");
    $salles = $stmtSalles->fetchAll(PDO::FETCH_OBJ);

    $stmt = $pdo->prepare("
        SELECT e.id, e.idenseignant, e.jour, e.seance, e.salle, e.type,
               m.matiere, m.cours, m.td, m.tp, m.oral,
               ens.nom as ens_nom, ens.prenom as ens_prenom,
               cl.nom as classe, g.nom as groupe, f.acronyme as filiere
        FROM emploi_enseignant e
        JOIN matieres m ON m.id = e.idmatiere
        LEFT JOIN modules mo ON mo.id = m.module_id
        LEFT JOIN filiere f ON f.id = mo.id_filiere
        LEFT JOIN enseignant ens ON ens.id = e.idenseignant
        LEFT JOIN classe cl ON cl.id = e.idclasse
        LEFT JOIN groupe g ON g.id = e.idgroupe
        WHERE (mo.semestre_id = ? OR mo.semestre_id IS NULL) AND e.semaine = ?
    ");
    $stmt->execute([$semestre_id, $semaine]);
    $rows = $stmt->fetchAll(PDO::FETCH_OBJ);

    foreach ($rows as $r) {
        switch ($r->type) {
            case 'cours': $r->duree = (float)($r->cours ?: 2); break;
            case 'td':    $r->duree = (float)($r->td ?: 2);    break;
            case 'tp':    $r->duree = (float)($r->tp ?: 2);    break;
            case 'oral':  $r->duree = (float)($r->oral ?: 1);  break;
            default:      $r->duree = 2;
        }
    }

    $sessions = [];
    $roomStats = [];
    $dayStats = [];

    foreach ($jours as $j) {
        $dayStats[$j] = ['seances' => 0, 'heures' => 0];
    }
    foreach ($salles as $s) {
        $sessions[$s->nom] = array_fill_keys($jours, []);
        $roomStats[$s->nom] = ['seances' => 0, 'heures' => 0];
    }

    foreach ($rows as $r) {
        if (!$r->salle) continue;
        if (!isset($sessions[$r->salle])) {
            $sessions[$r->salle] = array_fill_keys($jours, []);
            $roomStats[$r->salle] = ['seances' => 0, 'heures' => 0];
        }

        $sessions[$r->salle][$r->jour][] = $r;
        $roomStats[$r->salle]['seances']++;
        $roomStats[$r->salle]['heures'] += $r->duree;

        $dayStats[$r->jour]['seances']++;
        $dayStats[$r->jour]['heures'] += $r->duree;
    }

    header('Content-Type: application/json');
    echo json_encode([
        'rooms'     => $salles,
        'sessions'  => $sessions,
        'roomStats' => $roomStats,
        'dayStats'  => $dayStats,
    ]);
    exit;
}

// 4. API : GET /emploi/data/{id}/{semestre_id}
if (preg_match('#^/emploi/data/([0-9]+)/([0-9]+)$#', $uri, $matches) && $method === 'GET') {
    $id = (int)$matches[1];
    $semestre_id = (int)$matches[2];

    $stmtEmplois = $pdo->prepare("
        SELECT e.*, m.matiere, f.acronyme, n.id as niveau, cl.nom as classe, g.nom as groupe
        FROM emploi_enseignant e
        LEFT JOIN matieres m ON m.id = e.idmatiere
        LEFT JOIN modules mo ON mo.id = m.module_id
        LEFT JOIN filiere f ON f.id = mo.id_filiere
        LEFT JOIN niveau n ON n.id = mo.id_niveau
        LEFT JOIN classe cl ON cl.id = e.idclasse
        LEFT JOIN groupe g ON g.id = e.idgroupe
        WHERE e.idenseignant = ? AND (mo.semestre_id = ? OR mo.semestre_id IS NULL)
    ");
    $stmtEmplois->execute([$id, $semestre_id]);
    $emplois = $stmtEmplois->fetchAll(PDO::FETCH_OBJ);
    foreach ($emplois as $e) {
        $e->acronyme = ($e->acronyme ?: '') . ($e->niveau ?: '');
    }

    $stmtMatieres = $pdo->prepare("
        SELECT m.id, m.matiere, me.type, m.cours, m.td, m.tp, m.oral,
               f.acronyme, n.id as niveau, cl.id as classe_id, cl.nom as classe,
               g.id as groupe_id, g.nom as groupe
        FROM matiere_enseignant me
        JOIN matieres m ON m.id = me.idmatiere
        LEFT JOIN modules mo ON mo.id = m.module_id
        LEFT JOIN filiere f ON f.id = mo.id_filiere
        LEFT JOIN niveau n ON n.id = mo.id_niveau
        LEFT JOIN groupe g ON g.id = me.idgroupe
        LEFT JOIN classe cl ON cl.id = g.idclasse
        WHERE me.idenseignant = ? AND (mo.semestre_id = ? OR mo.semestre_id IS NULL)
    ");
    $stmtMatieres->execute([$id, $semestre_id]);
    $rawMatieres = $stmtMatieres->fetchAll(PDO::FETCH_OBJ);

    $matieresMap = [];
    foreach ($rawMatieres as $item) {
        switch ($item->type) {
            case 'cours': $item->duree = (float)$item->cours; break;
            case 'td':    $item->duree = (float)$item->td;    break;
            case 'tp':    $item->duree = (float)$item->tp;    break;
            case 'oral':  $item->duree = (float)$item->oral;  break;
            default:      $item->duree = 2;
        }

        $item->acronyme = ($item->acronyme ?: '') . ($item->niveau ?: '');

        if ($item->type !== 'tp') {
            $item->groupe_id = null;
            $item->groupe = null;
        }

        $key = ($item->type === 'tp')
            ? ($item->id . '-' . $item->type . '-' . $item->groupe_id)
            : ($item->id . '-' . $item->type . '-' . $item->classe_id);

        if (!isset($matieresMap[$key])) {
            $matieresMap[$key] = $item;
        }
    }
    $matieres = array_values($matieresMap);

    if (empty($matieres)) {
        $stmtAllMat = $pdo->prepare("
            SELECT m.id, m.matiere, 'cours' as type, m.cours, m.td, m.tp, m.oral,
                   f.acronyme, n.id as niveau, null as classe_id, null as classe,
                   null as groupe_id, null as groupe
            FROM matieres m
            LEFT JOIN modules mo ON mo.id = m.module_id
            LEFT JOIN filiere f ON f.id = mo.id_filiere
            LEFT JOIN niveau n ON n.id = mo.id_niveau
            WHERE mo.semestre_id = ? OR mo.semestre_id IS NULL
            ORDER BY m.matiere ASC
        ");
        $stmtAllMat->execute([$semestre_id]);
        $matieres = $stmtAllMat->fetchAll(PDO::FETCH_OBJ);
        foreach ($matieres as $m) {
            $m->duree = (float)($m->cours ?: 2);
            $m->acronyme = ($m->acronyme ?: '') . ($m->niveau ?: '');
        }
    }

    header('Content-Type: application/json');
    echo json_encode([
        'emplois'  => $emplois,
        'matieres' => $matieres,
    ]);
    exit;
}

if (($uri === '/emploi/save' && $method === 'POST') ||
    ($uri === '/emploi/delete' && in_array($method, ['DELETE', 'POST']))) {
    require_once __DIR__ . '/app/PlanningSessions.php';
    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    list($status, $result) = $uri === '/emploi/save'
        ? savePlanningSession($pdo, $input)
        : deletePlanningSession($pdo, $input);
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($result);
    exit;
}

// 7. DONNÉES COMMUNES POUR LES VUES
$stmtTeachers = $pdo->query("SELECT id, nom, prenom, photo FROM enseignant ORDER BY nom ASC");
$enseignants = $stmtTeachers->fetchAll(PDO::FETCH_OBJ);

$stmtSem = $pdo->query("SELECT id, semestre FROM semestres");
$semestres = $stmtSem->fetchAll(PDO::FETCH_OBJ);

$stmtClasses = $pdo->query("SELECT id, nom, niveau, idfiliere FROM classe ORDER BY niveau, nom, id");
$classes = $stmtClasses->fetchAll(PDO::FETCH_OBJ);
$classesByTrack = [];
foreach ($classes as $cl) {
    $levelLabel = trim((string)$cl->niveau) === '' ? 'Niveau non renseigné' : 'Niveau ' . $cl->niveau;
    $classesByTrack[$cl->idfiliere][$levelLabel][] = $cl;
}
foreach ($classesByTrack as $levels) {
    foreach ($levels as $levelLabel => $members) {
        $names = [];
        foreach ($members as $cl) {
            $names[] = trim($cl->nom);
        }
        $counts = array_count_values($names);
        foreach ($members as $cl) {
            $name = trim($cl->nom);
            $cl->displayName = $counts[$name] > 1 ? $name . ' (n° ' . $cl->id . ')' : $name;
            $cl->fullLabel = $levelLabel . ' · ' . $cl->displayName;
        }
    }
}


$stmtSalles = $pdo->query("SELECT id, nom, capacite FROM salle ORDER BY nom ASC");
$salles = $stmtSalles->fetchAll(PDO::FETCH_OBJ);

$jours = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
$seances = [1, 2, 3, 4];

// Déterminer la vue active
$isRoomView = ($uri === '/emploi/salles');
$isDragView = ($uri === '/emploi' || $uri === '/emploi1');

if ($uri === '/emploi/plannings') {
    require __DIR__ . '/resources/views/emploi/plannings.php';
    exit;
}
$filieres = $pdo->query("SELECT id, acronyme FROM filiere ORDER BY acronyme, id")->fetchAll(PDO::FETCH_OBJ);

// 8. VUE CLASSIQUE : GET /emploi ou /emploi1
if ($isDragView) {
    ?>
    <!DOCTYPE html>
    <html lang="fr" data-entry="<?php echo htmlspecialchars($entry); ?>">
    <head>
        <meta charset="UTF-8">
        <title>Emploi du temps — IPEIG Gabès (Mode Glisser-Déposer)</title>
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="token_<?php echo md5('csrf'); ?>">
        <style>
            :root {
                --brand-dark: #0b1329;
                --brand-primary: #4f46e5;
                --brand-bg: #f8fafc;
            }
            body { background: var(--brand-bg); font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #1e293b; }
            .top-bar { background: var(--brand-dark); color: white; padding: 14px 28px; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid rgba(255,255,255,0.08); }
            .top-bar a { color: #a5b4fc; text-decoration: none; font-weight: 500; font-size: 13.5px; display: inline-flex; align-items: center; gap: 6px; }
            .top-bar a:hover { color: #ffffff; }
            .draggable { padding: 9px 12px; border-radius: 8px; cursor: grab; font-size: 12.5px; margin-bottom: 6px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); border: 1px solid rgba(0,0,0,0.06); }
            .draggable.cours { background: #eff6ff; border-left: 4px solid #3b82f6; color: #1e3a8a; }
            .draggable.td { background: #ecfdf5; border-left: 4px solid #10b981; color: #064e3b; }
            .draggable.tp { background: #f0fdfa; border-left: 4px solid #06b6d4; color: #164e63; }
            .draggable.oral { background: #faf5ff; border-left: 4px solid #8b5cf6; color: #581c87; }
            .dropzone { min-height: 90px; width: 22%; vertical-align: top; background: #ffffff; border: 1px dashed #cbd5e1; border-radius: 6px; transition: background 0.15s; }
            .dropzone.dragover { background: #e0e7ff; border-color: #6366f1; }
            .nav-tabs .nav-link { color: #64748b; font-weight: 500; font-size: 13px; }
            .nav-tabs .nav-link.active { color: var(--brand-primary); font-weight: 600; border-color: #cbd5e1 #cbd5e1 #fff; }
        </style>
    <link rel="stylesheet" href="<?php echo htmlspecialchars($assetBase); ?>/resources/css/planning.css">
    </head>
    <body class="individual">
        <div class="top-bar">
                <img src="<?php echo htmlspecialchars($assetBase); ?>/resources/img/ipeig_monogram.png" alt="IPEIG Logo" class="sk-logo" width="48" height="48">
            <div class="d-flex align-items-center gap-2">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"></path><path d="M6 12v5c3 3 9 3 12 0v-5"></path></svg>
                <h6 class="m-0 fw-bold">IPEIG Gabès — Planification Enseignants</h6>
            </div>
            <div>
                <a href="<?php echo htmlspecialchars($entry); ?>/emploi/board">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>
                    Planning général
                </a>
            </div>
        </div>

        <div class="container-fluid px-4 py-4">
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label for="enseignant_id" class="form-label fw-semibold text-secondary small">Enseignant</label>
                    <select id="enseignant_id" class="form-select shadow-sm">
                        <option value="">-- Choisir un enseignant --</option>
                        <?php foreach ($enseignants as $ens): ?>
                            <option value="<?php echo $ens->id; ?>"><?php echo htmlspecialchars($ens->prenom . ' ' . $ens->nom); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label for="semestre_id" class="form-label fw-semibold text-secondary small">Semestre</label>
                    <select id="semestre_id" class="form-select shadow-sm">
                        <?php foreach ($semestres as $sem): ?>
                            <option value="<?php echo $sem->id; ?>"><?php echo htmlspecialchars($sem->semestre); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="card mb-4 border-0 shadow-sm">
                <div class="card-header bg-white fw-semibold border-bottom py-3 d-flex align-items-center gap-2">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#4f46e5" stroke-width="2"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>
                    Matières disponibles à planifier (Glisser-déposer vers la grille)
                </div>
                <div class="card-body">
                    <div id="matieres" class="d-flex flex-wrap gap-2">
                        <span class="text-muted small">Sélectionnez un enseignant pour afficher ses matières.</span>
                    </div>
                </div>
            </div>

            <ul class="nav nav-tabs" id="weekTabs" role="tablist">
                <?php for ($i = 1; $i <= 14; $i++): ?>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $i == 1 ? 'active' : ''; ?>" data-week-tab href="#week<?php echo $i; ?>">
                            Semaine <?php echo $i; ?>
                        </a>
                    </li>
                <?php endfor; ?>
            </ul>

            <div class="tab-content mt-3">
                <?php for ($w = 1; $w <= 14; $w++): ?>
                    <div class="tab-pane fade <?php echo $w == 1 ? 'show active' : ''; ?>" id="week<?php echo $w; ?>">
                        <div class="table-responsive">
                            <table class="table table-bordered text-center align-middle bg-white shadow-sm rounded">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 12%;">Jour</th>
                                        <?php foreach ($seances as $s): ?>
                                            <th>Séance <?php echo $s; ?></th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($jours as $j): ?>
                                        <tr>
                                            <td class="fw-semibold text-secondary text-capitalize bg-light"><?php echo $j; ?></td>
                                            <?php foreach ($seances as $s): ?>
                                                <td class="dropzone p-2"
                                                    data-jour="<?php echo $j; ?>"
                                                    data-seance="<?php echo $s; ?>"
                                                    data-semaine="<?php echo $w; ?>"
                                                    data-index="0"></td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endfor; ?>
            </div>
        </div>

        <script src="<?php echo htmlspecialchars($assetBase); ?>/resources/js/emploi.js"></script>
    </body>
    </html>
    <?php
    exit;
}

// 9. VUES GRILLES : /emploi/board (Enseignants) OU /emploi/salles (Salles de cours)
$pageTitle = $isRoomView ? "Occupation des Salles de Cours — IPEIG Gabès" : "Emploi du Temps Général — IPEIG Gabès";
$headerTitle = $isRoomView ? "Occupation des salles" : "Planning des enseignants";
$headerSubtitle = $isRoomView ? "Planning d'occupation des amphithéâtres, salles et laboratoires" : "Planning hebdomadaire par enseignant et gestion des créneaux";
$filterPlaceholder = $isRoomView ? "Rechercher une salle..." : "Rechercher un enseignant...";
?>
<!DOCTYPE html>
<html lang="fr" data-entry="<?php echo htmlspecialchars($entry); ?>">
<head>
    <meta charset="UTF-8">
    <title><?php echo htmlspecialchars($pageTitle); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="token_<?php echo md5('csrf'); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --brand-primary: #4f46e5;
            --brand-primary-hover: #4338ca;
            --brand-dark: #0f172a;
            --brand-sidebar: #0b1329;
            --brand-bg: #f8fafc;
            --brand-border: #e2e8f0;
            --brand-text: #0f172a;
            --brand-muted: #64748b;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 0;
            background: var(--brand-bg);
            color: var(--brand-text);
            font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .sk-app { display: flex; min-height: 100vh; }

        /* SIDEBAR MODERNE */
        .sk-sidebar {
            width: 250px;
            background: var(--brand-sidebar);
            color: #fff;
            padding: 24px 16px;
            flex-shrink: 0;
            display: flex;
            flex-direction: column;
            border-right: 1px solid rgba(255,255,255,0.06);
        }
        .sk-logo-wrap {
            display: flex;
            align-items: center;
            gap: 12px;
            padding-bottom: 24px;
            margin-bottom: 20px;
            border-bottom: 1px solid rgba(255,255,255,0.08);
        }
        .sk-logo-icon {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            background: linear-gradient(135deg, #4f46e5, #06b6d4);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            box-shadow: 0 4px 12px rgba(79,70,229,0.3);
        }
        .sk-logo-text { font-weight: 700; font-size: 15px; letter-spacing: -0.3px; line-height: 1.2; color: #fff; }
        .sk-logo-sub { font-size: 11px; color: #94a3b8; font-weight: 500; }

        .sk-nav { display: flex; flex-direction: column; gap: 5px; flex: 1; }
        .sk-nav-section-title {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: #475569;
            margin: 16px 12px 6px;
        }
        .sk-nav-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 14px;
            border-radius: 9px;
            color: #94a3b8;
            text-decoration: none;
            font-size: 13.5px;
            font-weight: 500;
            transition: all 0.18s ease;
        }
        .sk-nav-item svg { flex-shrink: 0; }
        .sk-nav-item:hover { background: rgba(255,255,255,0.06); color: #fff; }
        .sk-nav-item.active {
            background: var(--brand-primary);
            color: #fff;
            font-weight: 600;
            box-shadow: 0 4px 14px rgba(79,70,229,0.35);
        }
        .sk-nav-badge {
            margin-left: auto;
            background: rgba(255,255,255,0.12);
            font-size: 11px;
            padding: 2px 7px;
            border-radius: 12px;
            font-weight: 600;
        }

        /* CONTENU PRINCIPAL */
        .sk-main { flex: 1; padding: 26px 32px; overflow-x: auto; }

        /* HEADER */
        .sk-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 22px;
        }
        .sk-header-title { font-size: 23px; font-weight: 700; color: #0f172a; margin: 0; letter-spacing: -0.5px; }
        .sk-header-subtitle { font-size: 13px; color: var(--brand-muted); margin: 3px 0 0; }
        .sk-user-profile {
            display: flex;
            align-items: center;
            gap: 10px;
            background: #fff;
            padding: 6px 12px;
            border-radius: 10px;
            border: 1px solid var(--brand-border);
            box-shadow: 0 1px 2px rgba(0,0,0,0.03);
        }
        .sk-user-avatar {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            background: #e0e7ff;
            color: var(--brand-primary);
            font-weight: 700;
            font-size: 13px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .sk-user-info { display: flex; flex-direction: column; }
        .sk-user-name { font-size: 13px; font-weight: 600; line-height: 1.2; }
        .sk-user-role { font-size: 11px; color: var(--brand-muted); }

        /* KPI STATS CARDS */
        .sk-kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }
        .sk-kpi-card {
            background: #fff;
            border: 1px solid var(--brand-border);
            border-radius: 12px;
            padding: 16px 18px;
            display: flex;
            align-items: center;
            gap: 14px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
            transition: transform 0.15s ease, box-shadow 0.15s ease;
        }
        .sk-kpi-card:hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(0,0,0,0.06); }
        .sk-kpi-icon {
            width: 44px;
            height: 44px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .sk-kpi-icon.blue { background: #e0e7ff; color: #4338ca; }
        .sk-kpi-icon.green { background: #dcfce7; color: #15803d; }
        .sk-kpi-icon.purple { background: #f3e8ff; color: #7e22ce; }
        .sk-kpi-icon.cyan { background: #cffafe; color: #0e7490; }
        .sk-kpi-value { font-size: 21px; font-weight: 700; line-height: 1.1; color: #0f172a; margin-top: 2px; }
        .sk-kpi-label { font-size: 12px; font-weight: 600; color: var(--brand-muted); }

        /* TOOLBAR */
        .sk-toolbar {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 20px;
            flex-wrap: wrap;
            background: #fff;
            padding: 12px 18px;
            border-radius: 12px;
            border: 1px solid var(--brand-border);
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
        }
        .sk-search-wrap {
            position: relative;
            min-width: 260px;
            display: flex;
            align-items: center;
        }
        .sk-search-icon {
            position: absolute;
            left: 12px;
            color: #94a3b8;
            pointer-events: none;
        }
        .sk-search-input {
            width: 100%;
            border: 1px solid var(--brand-border);
            border-radius: 9px;
            padding: 8px 34px 8px 36px;
            font-size: 13.5px;
            background: #f8fafc;
            color: #0f172a;
            outline: none;
            transition: all 0.15s;
        }
        .sk-search-input:focus {
            background: #fff;
            border-color: var(--brand-primary);
            box-shadow: 0 0 0 3px rgba(79,70,229,0.12);
        }
        .sk-clear-btn {
            position: absolute;
            right: 10px;
            background: none;
            border: none;
            cursor: pointer;
            color: #94a3b8;
            padding: 2px;
            display: none;
            align-items: center;
            justify-content: center;
        }
        .sk-clear-btn:hover { color: #0f172a; }

        .sk-select {
            border: 1px solid var(--brand-border);
            border-radius: 9px;
            padding: 8px 14px;
            font-size: 13.5px;
            background: #f8fafc;
            color: #0f172a;
            outline: none;
            font-weight: 500;
            cursor: pointer;
            transition: border-color 0.15s;
        }
        .sk-select:focus { border-color: var(--brand-primary); background: #fff; }

        .sk-week-nav {
            display: flex;
            align-items: center;
            gap: 10px;
            background: #f8fafc;
            border: 1px solid var(--brand-border);
            border-radius: 9px;
            padding: 4px 12px;
            font-size: 13px;
            font-weight: 600;
        }
        .sk-icon-btn {
            border: none;
            background: #fff;
            cursor: pointer;
            width: 26px;
            height: 26px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #475569;
            box-shadow: 0 1px 2px rgba(0,0,0,0.05);
            transition: all 0.15s;
        }
        .sk-icon-btn:hover:not(:disabled) { background: var(--brand-primary); color: #fff; }
        .sk-icon-btn:disabled { opacity: 0.35; cursor: not-allowed; }

        .sk-spacer { flex: 1; }

        .sk-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            border: none;
            border-radius: 9px;
            padding: 9px 16px;
            font-size: 13.5px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .sk-btn-primary {
            background: var(--brand-primary);
            color: #fff;
            box-shadow: 0 2px 6px rgba(79,70,229,0.3);
        }
        .sk-btn-primary:hover { background: var(--brand-primary-hover); transform: translateY(-1px); }
        .sk-btn-ghost {
            background: #fff;
            border: 1px solid var(--brand-border);
            color: #475569;
        }
        .sk-btn-ghost:hover { background: #f8fafc; color: #0f172a; }

        /* TABLE GRILLE D'EMPLOI */
        .sk-table-wrap {
            background: #fff;
            border-radius: 14px;
            border: 1px solid var(--brand-border);
            overflow: auto;
            box-shadow: 0 2px 8px rgba(0,0,0,0.03);
        }
        .sk-board {
            border-collapse: separate;
            border-spacing: 0;
            width: 100%;
            min-width: 950px;
        }
        .sk-board th, .sk-board td {
            border-bottom: 1px solid var(--brand-border);
            border-right: 1px solid var(--brand-border);
            vertical-align: top;
        }

        /* Colonne Jour à gauche */
        .sk-day-col {
            width: 135px;
            padding: 16px 14px;
            background: #f8fafc;
            position: sticky;
            left: 0;
            z-index: 10;
            border-right: 2px solid #cbd5e1 !important;
        }
        .sk-day-badge {
            font-weight: 700;
            font-size: 13.5px;
            text-transform: capitalize;
            color: #1e293b;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .sk-day-stats {
            font-size: 11px;
            color: var(--brand-muted);
            margin-top: 6px;
            line-height: 1.4;
            font-weight: 500;
        }

        /* Colonnes Enseignants / Salles */
        .sk-filter-col {
            padding: 14px 12px;
            min-width: 175px;
            max-width: 230px;
            background: #ffffff;
        }
        .sk-col-head {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 4px;
        }
        .sk-avatar-fallback {
            background: linear-gradient(135deg, #e0e7ff, #ede9fe);
            color: #4338ca;
            width: 42px;
            height: 42px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 13.5px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.05);
        }
        .sk-col-title {
            font-size: 13px;
            font-weight: 600;
            color: #0f172a;
            margin-top: 4px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 165px;
        }
        .sk-col-stats {
            display: flex;
            gap: 6px;
            margin-top: 2px;
        }
        .stat-pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11px;
            padding: 2px 7px;
            border-radius: 6px;
            background: #f1f5f9;
            color: #475569;
            font-weight: 600;
        }

        /* CELLULES DU PLANNING */
        .sk-cell {
            padding: 8px;
            min-height: 100px;
            min-width: 175px;
            background: #ffffff;
            position: relative;
            transition: background 0.15s ease;
        }
        .sk-cell:hover { background: #fafcff; }

        /* BOUTON D'AJOUT RAPIDE DANS CELLULE */
        .sk-cell-add-btn {
            display: none;
            width: 100%;
            margin-top: 6px;
            border: 1px dashed #cbd5e1;
            background: #ffffff;
            border-radius: 6px;
            padding: 5px 8px;
            font-size: 11.5px;
            font-weight: 600;
            color: #64748b;
            cursor: pointer;
            align-items: center;
            justify-content: center;
            gap: 4px;
            transition: all 0.15s;
        }
        .sk-cell:hover .sk-cell-add-btn { display: flex; }
        .sk-cell-add-btn:hover {
            border-color: var(--brand-primary);
            color: var(--brand-primary);
            background: #f5f3ff;
        }

        /* SÉANCES CHIPS (CARTES) */
        .sk-chip {
            border-radius: 8px;
            padding: 8px 10px;
            font-size: 11.5px;
            margin-bottom: 6px;
            position: relative;
            border: 1px solid rgba(0,0,0,0.06);
            box-shadow: 0 1px 3px rgba(0,0,0,0.04);
            transition: transform 0.1s, box-shadow 0.1s;
        }
        .sk-chip:hover { transform: translateY(-1px); box-shadow: 0 4px 8px rgba(0,0,0,0.08); }
        .sk-chip-header {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 4px;
        }
        .sk-chip-badge {
            font-size: 10px;
            font-weight: 700;
            padding: 1px 5px;
            border-radius: 4px;
            letter-spacing: 0.3px;
        }
        .sk-badge-cours { background: #dbeafe; color: #1e40af; }
        .sk-badge-td { background: #dcfce7; color: #166534; }
        .sk-badge-tp { background: #e0f2fe; color: #0369a1; }
        .sk-badge-oral { background: #f3e8ff; color: #6b21a8; }

        .sk-chip-seance {
            font-weight: 700;
            font-size: 11px;
            color: #475569;
        }
        .sk-chip .rm {
            margin-left: auto;
            border: none;
            background: none;
            cursor: pointer;
            color: #94a3b8;
            padding: 2px;
            border-radius: 4px;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: color 0.15s, background 0.15s;
        }
        .sk-chip .rm:hover { color: #ef4444; background: rgba(239,68,68,0.1); }

        .sk-chip-title {
            font-weight: 700;
            font-size: 12px;
            color: #0f172a;
            line-height: 1.25;
            margin-bottom: 3px;
        }
        .sk-chip-meta {
            font-size: 11px;
            color: var(--brand-muted);
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .sk-chip.cours { background: #eff6ff; border-left: 3.5px solid #3b82f6; }
        .sk-chip.td { background: #f0fdf4; border-left: 3.5px solid #22c55e; }
        .sk-chip.tp { background: #f0fdfa; border-left: 3.5px solid #06b6d4; }
        .sk-chip.oral { background: #faf5ff; border-left: 3.5px solid #a855f7; }

        /* MODAL */
        .sk-modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(15,23,42,0.6);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 1000;
            backdrop-filter: blur(4px);
        }
        .sk-modal {
            background: #fff;
            border-radius: 14px;
            padding: 24px 28px;
            width: 440px;
            max-width: 92vw;
            box-shadow: 0 20px 40px rgba(0,0,0,0.2);
            border: 1px solid var(--brand-border);
            animation: modalFadeIn 0.15s ease-out;
        }
        @keyframes modalFadeIn {
            from { opacity: 0; transform: scale(0.96); }
            to { opacity: 1; transform: scale(1); }
        }
        .sk-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            padding-bottom: 12px;
            border-bottom: 1px solid var(--brand-border);
        }
        .sk-modal-title { font-size: 17px; font-weight: 700; color: #0f172a; margin: 0; }
        .sk-modal-close {
            background: none;
            border: none;
            cursor: pointer;
            color: #94a3b8;
            padding: 4px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .sk-modal-close:hover { color: #0f172a; background: #f1f5f9; }

        .sk-form-group { margin-bottom: 14px; }
        .sk-form-label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: #475569;
            margin-bottom: 5px;
        }
        .sk-form-control {
            width: 100%;
            border: 1px solid var(--brand-border);
            border-radius: 8px;
            padding: 9px 12px;
            font-size: 13.5px;
            background: #fff;
            outline: none;
            box-sizing: border-box;
            transition: border-color 0.15s;
        }
        .sk-form-control:focus {
            border-color: var(--brand-primary);
            box-shadow: 0 0 0 3px rgba(79,70,229,0.1);
        }
        .sk-form-row { display: flex; gap: 12px; }
        .sk-form-row .sk-form-group { flex: 1; }

        .sk-modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 20px;
            padding-top: 14px;
            border-top: 1px solid var(--brand-border);
        }
        /* TOAST NOTIFICATIONS */
        #toast-container {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 9999;
            display: flex;
            flex-direction: column;
            gap: 8px;
            pointer-events: none;
        }
        .sk-toast {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 16px;
            border-radius: 10px;
            background: #fff;
            border: 1px solid var(--brand-border);
            box-shadow: 0 8px 24px rgba(0,0,0,0.12);
            font-size: 13px;
            font-weight: 500;
            color: #0f172a;
            pointer-events: auto;
            opacity: 0;
            transform: translateX(40px);
            transition: all 0.3s cubic-bezier(0.16, 1, 0.3, 1);
            max-width: 380px;
        }
        .sk-toast-visible { opacity: 1; transform: translateX(0); }
        .sk-toast-exit { opacity: 0; transform: translateX(40px) scale(0.95); }
        .sk-toast-icon { flex-shrink: 0; }
        .sk-toast-msg { flex: 1; }
        .sk-toast-close { background: none; border: none; cursor: pointer; color: #94a3b8; font-size: 18px; padding: 0 2px; line-height: 1; }
        .sk-toast-close:hover { color: #0f172a; }
        .sk-toast-success { border-left: 4px solid #22c55e; }
        .sk-toast-success .sk-toast-icon { color: #22c55e; }
        .sk-toast-error { border-left: 4px solid #ef4444; }
        .sk-toast-error .sk-toast-icon { color: #ef4444; }
        .sk-toast-warning { border-left: 4px solid #f59e0b; }
        .sk-toast-warning .sk-toast-icon { color: #f59e0b; }
        .sk-toast-info { border-left: 4px solid #3b82f6; }
        .sk-toast-info .sk-toast-icon { color: #3b82f6; }

        /* CONFLICT DETECTION */
        .sk-chip.sk-conflict {
            border: 2px solid #ef4444 !important;
            box-shadow: 0 0 0 3px rgba(239,68,68,0.15), 0 2px 6px rgba(239,68,68,0.1);
            animation: conflictPulse 2s infinite;
        }
        @keyframes conflictPulse {
            0%, 100% { box-shadow: 0 0 0 3px rgba(239,68,68,0.15), 0 2px 6px rgba(239,68,68,0.1); }
            50% { box-shadow: 0 0 0 5px rgba(239,68,68,0.1), 0 4px 12px rgba(239,68,68,0.15); }
        }
        .sk-conflict-badge {
            position: absolute;
            top: -6px;
            right: -6px;
            width: 22px;
            height: 22px;
            border-radius: 50%;
            background: #ef4444;
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 2px 6px rgba(239,68,68,0.4);
            z-index: 5;
        }

        /* SKELETON LOADING */
        .sk-skeleton-line {
            height: 12px;
            border-radius: 6px;
            background: linear-gradient(90deg, #f1f5f9 25%, #e2e8f0 50%, #f1f5f9 75%);
            background-size: 200% 100%;
            animation: skeletonShimmer 1.5s infinite;
            margin-bottom: 8px;
        }
        .sk-skeleton-line.short { width: 60%; }
        @keyframes skeletonShimmer {
            0% { background-position: 200% 0; }
            100% { background-position: -200% 0; }
        }

        /* SPINNER */
        .sk-spinner {
            animation: spin 0.8s linear infinite;
        }
        @keyframes spin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }

        /* SCHEDULE POPUP */
        .sk-schedule-popup {
            background: #fff;
            border-radius: 16px;
            width: 92vw;
            max-width: 980px;
            max-height: 88vh;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            box-shadow: 0 25px 60px rgba(0,0,0,0.25);
            border: 1px solid var(--brand-border);
            animation: modalFadeIn 0.2s ease-out;
        }
        .sk-popup-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 20px 24px;
            border-bottom: 1px solid var(--brand-border);
            background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
        }
        .sk-popup-title-wrap {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .sk-popup-icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            background: linear-gradient(135deg, #4f46e5, #06b6d4);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 12px rgba(79,70,229,0.3);
        }
        .sk-popup-title { font-size: 18px; font-weight: 700; color: #0f172a; margin: 0; }
        .sk-popup-subtitle { font-size: 12px; color: var(--brand-muted); margin: 2px 0 0; }
        .sk-popup-actions { display: flex; align-items: center; gap: 8px; }
        .sk-popup-close {
            background: none;
            border: none;
            cursor: pointer;
            color: #94a3b8;
            padding: 6px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .sk-popup-close:hover { color: #0f172a; background: #f1f5f9; }
        .sk-popup-body {
            padding: 20px 24px;
            overflow-y: auto;
            flex: 1;
        }
        .sk-popup-loading {
            text-align: center;
            color: var(--brand-muted);
            padding: 40px;
            font-size: 14px;
        }
        .sk-popup-empty {
            text-align: center;
            color: var(--brand-muted);
            padding: 40px;
        }
        .sk-popup-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12.5px;
        }
        .sk-popup-table th {
            background: #f8fafc;
            padding: 10px 8px;
            font-weight: 700;
            font-size: 12px;
            color: #334155;
            border-bottom: 2px solid #e2e8f0;
            text-align: center;
        }
        .sk-popup-table th small {
            display: block;
            font-weight: 500;
            color: #94a3b8;
            font-size: 10px;
            margin-top: 2px;
        }
        .sk-popup-th-day { width: 100px; text-align: left; }
        .sk-popup-table td {
            padding: 8px;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: top;
            text-align: center;
        }
        .sk-popup-td-day {
            font-weight: 700;
            color: #1e293b;
            text-transform: capitalize;
            text-align: left;
            background: #fafbfc;
            border-right: 2px solid #e2e8f0;
        }
        .sk-popup-td-empty { }
        .sk-popup-free {
            color: #cbd5e1;
            font-style: italic;
            font-size: 11px;
        }
        .sk-popup-td-session { }
        .sk-popup-chip {
            border-radius: 6px;
            padding: 6px 8px;
            margin-bottom: 4px;
            text-align: left;
            border: 1px solid rgba(0,0,0,0.04);
        }
        .sk-popup-chip.cours { background: #eff6ff; border-left: 3px solid #3b82f6; }
        .sk-popup-chip.td { background: #f0fdf4; border-left: 3px solid #22c55e; }
        .sk-popup-chip.tp { background: #f0fdfa; border-left: 3px solid #06b6d4; }
        .sk-popup-chip.oral { background: #faf5ff; border-left: 3px solid #a855f7; }
        .sk-popup-chip-type {
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 0.5px;
            display: inline-block;
            padding: 1px 5px;
            border-radius: 3px;
            margin-bottom: 2px;
        }
        .sk-popup-chip-name { font-weight: 700; font-size: 12px; color: #0f172a; margin-bottom: 1px; }
        .sk-popup-chip-detail { font-size: 11px; color: #64748b; }

        .sk-popup-summary {
            display: flex;
            gap: 24px;
            margin-top: 16px;
            padding: 14px 18px;
            background: linear-gradient(135deg, #f8fafc, #eff6ff);
            border-radius: 10px;
            border: 1px solid #e2e8f0;
        }
        .sk-popup-stat {
            font-size: 13px;
            color: #475569;
        }
        .sk-popup-stat strong {
            color: #4f46e5;
            font-size: 18px;
            font-weight: 700;
            margin-right: 4px;
        }

        /* KEYBOARD SHORTCUTS BADGE */
        .sk-shortcuts-hint {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 11px;
            color: #94a3b8;
            margin-top: 8px;
        }
        .sk-kbd {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 20px;
            height: 20px;
            padding: 0 5px;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 600;
            font-family: inherit;
            color: #475569;
        }

        /* CLICKABLE COLUMN HEADERS */
        thead .sk-filter-col { cursor: pointer; transition: background 0.15s; }
        thead .sk-filter-col:hover { background: #f8fafc; }
    </style>
    <link rel="stylesheet" href="<?php echo htmlspecialchars($assetBase); ?>/resources/css/planning.css">
</head>
<body>
<div class="sk-app">

    <!-- SIDEBAR -->
    <aside class="sk-sidebar">
        <div class="sk-logo-wrap">
            <img class="sk-faculty-logo" src="<?php echo htmlspecialchars($assetBase); ?>/resources/img/ipeig_monogram.png" alt="Logo de l’IPEIG Gabès" width="56" height="56">
            <div>
                <div class="sk-logo-text">PlanifProf</div>
                <div class="sk-logo-sub">IPEIG Gabès</div>
            </div>
        </div>

        <nav class="sk-nav" aria-label="Menu du planning">
            <div class="sk-nav-section-title">Navigation</div>
            <a href="<?php echo htmlspecialchars($entry); ?>/emploi/board" class="sk-nav-item <?php echo !$isRoomView ? 'active' : ''; ?>">
                <svg class="planning-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="<?php echo htmlspecialchars($assetBase); ?>/resources/img/planning-icons.svg#faculty"></use></svg>
                <span>Enseignants</span>
            </a>
            <a href="<?php echo htmlspecialchars($entry); ?>/emploi/salles" class="sk-nav-item <?php echo $isRoomView ? 'active' : ''; ?>">
                <svg class="planning-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="<?php echo htmlspecialchars($assetBase); ?>/resources/img/planning-icons.svg#room"></use></svg>
                <span>Salles de cours</span>
                <span class="sk-nav-badge"><?php echo count($salles); ?></span>
            </a>
            <a href="<?php echo htmlspecialchars($entry); ?>/emploi" class="sk-nav-item">
                <svg class="planning-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="<?php echo htmlspecialchars($assetBase); ?>/resources/img/planning-icons.svg#editor"></use></svg>
                <span>Éditeur de séances</span>
            </a>

            <a class="sk-nav-item" href="<?php echo htmlspecialchars($entry); ?>/emploi/plannings"><svg class="planning-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="<?php echo htmlspecialchars($assetBase); ?>/resources/img/planning-icons.svg#timetable"></use></svg><span>Emplois par enseignant</span></a>
            <details class="track-nav">
                <summary>Filières</summary>
                <?php foreach ($filieres as $f): ?>
                    <details class="track-group" open>
                        <summary><?php echo htmlspecialchars($f->acronyme); ?></summary>
                        <?php $trackUrl = htmlspecialchars($entry) . '/emploi/plannings?vue=filiere&amp;id=' . (int)$f->id; ?>
                        <a class="sk-nav-item" href="<?php echo $trackUrl; ?>">Toute la filière</a>
                        <?php foreach (isset($classesByTrack[$f->id]) ? $classesByTrack[$f->id] : [] as $level => $members): ?>
                            <div class="track-level">
                                <span><?php echo htmlspecialchars($level); ?></span>
                                <div class="track-class-links">
                                    <?php foreach ($members as $cl): ?>
                                        <a class="sk-nav-item" aria-label="<?php echo htmlspecialchars($f->acronyme . ' · ' . $cl->fullLabel); ?>" href="<?php echo $trackUrl; ?>&amp;classe=<?php echo (int)$cl->id; ?>"><?php echo htmlspecialchars($cl->displayName); ?></a>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </details>
                <?php endforeach; ?>
            </details>
        </nav>
    </aside>

    <!-- MAIN CONTENT -->
    <div class="sk-main">
        <header class="sk-header">
            <div>
                <h1 class="sk-header-title"><?php echo htmlspecialchars($headerTitle); ?></h1>
                <p class="sk-header-subtitle"><?php echo htmlspecialchars($headerSubtitle); ?></p>
            </div>
            <div class="sk-user-profile">
                <img class="sk-admin-logo" src="<?php echo htmlspecialchars($assetBase); ?>/resources/img/ipeig_monogram.png" alt="" width="40" height="40">
                <div class="sk-user-info">
                    <span class="sk-user-name">Administration IPEIG Gabès</span>
                    <span class="sk-user-role">Responsable Pédagogique</span>
                </div>
            </div>
        </header>

        <!-- KPI STATS CARDS -->
        <div class="sk-kpi-grid">
            <div class="sk-kpi-card">
                <div class="sk-kpi-icon blue">
                    <svg class="planning-icon" width="22" height="22" aria-hidden="true" focusable="false"><use href="<?php echo htmlspecialchars($assetBase); ?>/resources/img/planning-icons.svg#timetable"></use></svg>
                </div>
                <div>
                    <div class="sk-kpi-label">Séances Planifiées</div>
                    <div class="sk-kpi-value" id="kpi_sessions">--</div>
                </div>
            </div>
            <div class="sk-kpi-card">
                <div class="sk-kpi-icon green">
                    <svg class="planning-icon" width="22" height="22" aria-hidden="true" focusable="false"><use href="<?php echo htmlspecialchars($assetBase); ?>/resources/img/planning-icons.svg#hours"></use></svg>
                </div>
                <div>
                    <div class="sk-kpi-label">Volume Horaire</div>
                    <div class="sk-kpi-value" id="kpi_hours">--</div>
                </div>
            </div>
            <div class="sk-kpi-card">
                <div class="sk-kpi-icon purple">
                    <svg class="planning-icon" width="22" height="22" aria-hidden="true" focusable="false"><use href="<?php echo htmlspecialchars($assetBase); ?>/resources/img/planning-icons.svg#<?php echo $isRoomView ? 'room' : 'faculty'; ?>"></use></svg>
                </div>
                <div>
                    <div class="sk-kpi-label"><?php echo $isRoomView ? "Salles Occupées" : "Enseignants Affectés"; ?></div>
                    <div class="sk-kpi-value" id="kpi_teachers">--</div>
                </div>
            </div>
        </div>

        <!-- BARRE D'OUTILS -->
        <div class="sk-toolbar">
            <div class="sk-search-wrap">
                <svg class="sk-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                <input type="text" id="teacher_filter" aria-label="<?php echo htmlspecialchars($filterPlaceholder); ?>" class="sk-search-input" placeholder="<?php echo htmlspecialchars($filterPlaceholder); ?>">
                <button type="button" id="btn_clear_filter" class="sk-clear-btn" title="Effacer la recherche">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                </button>
            </div>

            <select id="semestre_id" aria-label="Semestre" class="sk-select">
                <?php foreach ($semestres as $sem): ?>
                    <option value="<?php echo $sem->id; ?>"><?php echo htmlspecialchars($sem->semestre); ?></option>
                <?php endforeach; ?>
            </select>

            <div class="sk-week-nav">
                <button id="week_prev" class="sk-icon-btn" title="Semaine précédente">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"></polyline></svg>
                </button>
                <span id="week_label">Semaine 1</span>
                <button id="week_next" class="sk-icon-btn" title="Semaine suivante">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"></polyline></svg>
                </button>
            </div>

            <div class="sk-spacer"></div>

            <button id="btn_print_board" class="sk-btn sk-btn-ghost" title="Imprimer le planning (Ctrl+P)">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
                <span>Imprimer</span>
            </button>

            <button id="btn_add_session" class="sk-btn sk-btn-primary">
                <svg class="planning-icon" width="16" height="16" aria-hidden="true" focusable="false"><use href="<?php echo htmlspecialchars($assetBase); ?>/resources/img/planning-icons.svg#add"></use></svg>
                <span>Planifier une séance</span>
            </button>
        </div>

        <!-- GRILLE DE PLANNING -->
        <div id="filter_empty" role="status" hidden>Aucun résultat pour cette recherche.</div>
        <div class="sk-table-wrap">
            <table class="sk-board">
                <thead>
                    <tr>
                        <th class="sk-day-col">Jour</th>
                        <?php if ($isRoomView): ?>
                            <!-- COLONNES SALLES DE COURS -->
                            <?php foreach ($salles as $s): ?>
                                <th class="sk-filter-col" data-filter-name="<?php echo strtolower(htmlspecialchars($s->nom)); ?>">
                                    <div class="sk-col-head">
                                        <div class="sk-avatar-fallback" style="background: linear-gradient(135deg, #dcfce7, #dbeafe); color: #166534;">
                                            <svg class="planning-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="<?php echo htmlspecialchars($assetBase); ?>/resources/img/planning-icons.svg#room"></use></svg>
                                        </div>
                                        <div class="sk-col-title" title="<?php echo htmlspecialchars($s->nom); ?>">
                                            <?php echo htmlspecialchars($s->nom); ?>
                                        </div>
                                        <div class="sk-col-stats" id="stats_<?php echo preg_replace('/\s+/', '_', $s->nom); ?>">
                                            <span class="stat-pill"><?php echo $s->capacite; ?> pl.</span>
                                            <span class="stat-pill">0h</span>
                                        </div>
                                    </div>
                                </th>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <!-- COLONNES ENSEIGNANTS -->
                            <?php foreach ($enseignants as $ens): ?>
                                <th class="sk-filter-col" data-filter-name="<?php echo strtolower(htmlspecialchars($ens->prenom . ' ' . $ens->nom)); ?>">
                                    <div class="sk-col-head">
                                        <div class="sk-avatar-fallback">
                                            <?php echo htmlspecialchars(mb_strtoupper(mb_substr($ens->prenom, 0, 1, 'UTF-8') . mb_substr($ens->nom, 0, 1, 'UTF-8'), 'UTF-8')); ?>
                                        </div>
                                        <div class="sk-col-title" title="<?php echo htmlspecialchars($ens->prenom . ' ' . $ens->nom); ?>">
                                            <?php echo htmlspecialchars($ens->prenom . ' ' . $ens->nom); ?>
                                        </div>
                                        <div class="sk-col-stats" id="stats_<?php echo $ens->id; ?>">
                                            <span class="stat-pill">0h</span>
                                            <span class="stat-pill">0</span>
                                        </div>
                                    </div>
                                </th>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($jours as $j): ?>
                        <tr>
                            <td class="sk-day-col">
                                <div class="sk-day-badge">
                                    <svg class="planning-icon" width="14" height="14" aria-hidden="true" focusable="false"><use href="<?php echo htmlspecialchars($assetBase); ?>/resources/img/planning-icons.svg#day"></use></svg>
                                    <span><?php echo $j; ?></span>
                                </div>
                                <div class="sk-day-stats" id="daystats_<?php echo $j; ?>">0h · 0 séances</div>
                            </td>
                            <?php if ($isRoomView): ?>
                                <?php foreach ($salles as $s): ?>
                                    <td class="sk-cell" data-room="<?php echo htmlspecialchars($s->nom); ?>" data-jour="<?php echo $j; ?>"></td>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <?php foreach ($enseignants as $ens): ?>
                                    <td class="sk-cell" data-teacher="<?php echo $ens->id; ?>" data-jour="<?php echo $j; ?>"></td>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- MODAL PLANIFIER UNE SÉANCE -->
    <div id="add_modal" class="sk-modal-overlay" style="display:none;">
        <div class="sk-modal" role="dialog" aria-modal="true" aria-labelledby="session-title">
            <div class="sk-modal-header">
                <h3 id="session-title" class="sk-modal-title">Planifier une séance</h3>
                <button type="button" id="modal_close_icon" class="sk-modal-close" title="Fermer">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                </button>
            </div>

            <div class="sk-form-group">
                <label for="modal_teacher" class="sk-form-label">Enseignant</label>
                <select id="modal_teacher" class="sk-form-control">
                    <option value="">-- Choisir un enseignant --</option>
                    <?php foreach ($enseignants as $ens): ?>
                        <option value="<?php echo $ens->id; ?>"><?php echo htmlspecialchars($ens->prenom . ' ' . $ens->nom); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="sk-form-group">
                <label for="modal_matiere" class="sk-form-label">Matière</label>
                <select id="modal_matiere" class="sk-form-control">
                    <option value="">-- Choisir un enseignant d'abord --</option>
                </select>
            </div>

            <div class="sk-form-row">
                <div class="sk-form-group">
                    <label for="modal_type" class="sk-form-label">Type</label>
                    <select id="modal_type" class="sk-form-control">
                        <option value="cours">Cours</option>
                        <option value="td">TD</option>
                        <option value="tp">TP</option>
                        <option value="oral">Oral / Colle</option>
                    </select>
                </div>
                <div class="sk-form-group">
                    <label for="modal_classe" class="sk-form-label">Classe / Promotion</label>
                    <select id="modal_classe" class="sk-form-control">
                        <option value="">-- Choisir une classe --</option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?php echo $c->id; ?>"><?php echo htmlspecialchars($c->nom); ?> (Niveau <?php echo $c->niveau; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="sk-form-row">
                <div class="sk-form-group">
                    <label for="modal_jour" class="sk-form-label">Jour</label>
                    <select id="modal_jour" class="sk-form-control">
                        <?php foreach ($jours as $j): ?>
                            <option value="<?php echo $j; ?>"><?php echo ucfirst($j); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sk-form-group">
                    <label for="modal_seance" class="sk-form-label">Créneau horaire</label>
                    <select id="modal_seance" class="sk-form-control">
                        <option value="1">Séance 1 (08:15 - 10:15)</option>
                        <option value="2">Séance 2 (10:30 - 12:30)</option>
                        <option value="3">Séance 3 (13:45 - 15:45)</option>
                        <option value="4">Séance 4 (16:00 - 18:00)</option>
                    </select>
                </div>
            </div>

            <div class="sk-form-group">
                <label for="modal_salle" class="sk-form-label">Salles disponibles sur ce créneau</label>
                <select id="modal_salle" class="sk-form-control">
                    <option value="">-- Sélectionner une salle --</option>
                    <?php foreach ($salles as $s): ?>
                        <option value="<?php echo htmlspecialchars($s->nom); ?>"><?php echo htmlspecialchars($s->nom); ?> (<?php echo $s->capacite; ?> places)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="sk-modal-actions">
                <button type="button" id="modal_cancel" class="sk-btn sk-btn-ghost">Annuler</button>
                <button type="button" id="modal_save" class="sk-btn sk-btn-primary">Enregistrer la séance</button>
            </div>
        </div>
    </div>

</div>

<script src="<?php echo htmlspecialchars($assetBase); ?>/resources/js/emploi_board.js"></script>
</body>
</html>
