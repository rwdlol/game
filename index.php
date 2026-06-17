<?php
// ============================================================================
// EIGNER PHP-STATE-BROKER (DATENBANK-ERSATZ FÜR LOKALES NETZWERK)
// ============================================================================
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    $stateFile = __DIR__ . '/game_state.json';
    
    // Sicheres Öffnen der Datei mit flock gegen Schreibkonflikte bei hoher Abfragerate
    $fp = fopen($stateFile, 'c+');
    $data = [];
    
    if ($fp && flock($fp, LOCK_EX)) {
        $size = filesize($stateFile);
        if ($size > 0) {
            $content = fread($fp, $size);
            $data = json_decode($content, true) ?: [];
        }
        
        $now = time();
        
        // Inaktive Spieler entfernen (nach 4 Sekunden Inaktivität)
        foreach ($data as $id => $p) {
            if (!isset($p['lastSeen']) || ($now - $p['lastSeen'] > 4)) {
                unset($data[$id]);
            }
        }
        
        // Eingehende POST-Aktualisierungen verarbeiten
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            if ($input && isset($input['id'])) {
                $playerId = $input['id'];
                $input['lastSeen'] = $now;
                
                // Schadenereignisse verarbeiten
                if (isset($input['damageEvents']) && is_array($input['damageEvents'])) {
                    foreach ($input['damageEvents'] as $evt) {
                        $targetId = $evt['targetId'];
                        $dmg = $evt['damage'];
                        if (isset($data[$targetId])) {
                            $data[$targetId]['health'] = max(0, ($data[$targetId]['health'] ?? 100) - $dmg);
                        }
                    }
                }
                
                // Autoritativen Server-Lebensbalken behalten (außer bei Respawn)
                if (isset($data[$playerId]) && !isset($input['resetHealth'])) {
                    if (isset($data[$playerId]['health'])) {
                        $input['health'] = min($input['health'], $data[$playerId]['health']);
                    }
                }
                
                // Temporäre Transferdaten bereinigen vor dem Speichern
                unset($input['damageEvents']);
                unset($input['resetHealth']);
                
                $data[$playerId] = $input;
            }
        }
        
        // Datei zurücksetzen und neuen Zustand schreiben
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data, JSON_UNESCAPED_SLASHES));
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    if ($fp) fclose($fp);
    
    echo json_encode($data);
    exit;
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>LAN Multiplayer Standoff 3D Arena</title>
    <style>
        body, html {
            margin: 0;
            padding: 0;
            overflow: hidden;
            width: 100%;
            height: 100%;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            user-select: none;
            background-color: #0d0d0c;
        }

        #game-container {
            width: 100%;
            height: 100%;
            position: relative;
        }

        /* Fadenkreuz */
        #crosshair {
            position: absolute;
            top: 50%;
            left: 50%;
            width: 12px;
            height: 12px;
            transform: translate(-50%, -50%);
            pointer-events: none;
            z-index: 10;
        }
        #crosshair::before, #crosshair::after {
            content: '';
            position: absolute;
            background: rgba(0, 255, 100, 0.9);
        }
        #crosshair::before {
            top: 5px; left: -8px; width: 28px; height: 2px;
        }
        #crosshair::after {
            top: -8px; left: 5px; width: 2px; height: 28px;
        }

        /* Scharfschützen-Zielfernrohr */
        #scope-overlay {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            pointer-events: none;
            z-index: 8;
            display: none;
            background: radial-gradient(circle at center, transparent 25%, black 55%);
        }
        .scope-line-h {
            position: absolute;
            top: 50%; left: 0; width: 100%; height: 2px;
            background: rgba(0, 0, 0, 0.9);
        }
        .scope-line-v {
            position: absolute;
            left: 50%; top: 0; width: 2px; height: 100%;
            background: rgba(0, 0, 0, 0.9);
        }

        /* Namensschilder über den Spielern */
        .player-label {
            position: absolute;
            color: #fff;
            background: rgba(10, 10, 10, 0.85);
            border: 1px solid rgba(255, 136, 0, 0.6);
            padding: 3px 10px;
            border-radius: 4px;
            font-size: 0.8em;
            font-weight: bold;
            transform: translate(-50%, -100%);
            pointer-events: none;
            z-index: 9;
            white-space: nowrap;
        }

        /* Startbildschirm */
        #blocker {
            position: absolute;
            width: 100%;
            height: 100%;
            background-color: rgba(10, 10, 10, 0.9);
            color: #fff;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            z-index: 100;
            text-align: center;
        }

        #instructions {
            background: rgba(24, 22, 20, 0.97);
            padding: 35px 50px;
            border-radius: 10px;
            border: 2px solid #ff8800;
            box-shadow: 0 0 30px rgba(255, 136, 0, 0.35);
            max-width: 480px;
        }

        input[type="text"] {
            background: #1a1a1a;
            border: 1px solid #ff8800;
            color: #fff;
            padding: 12px 15px;
            font-size: 1.15em;
            border-radius: 4px;
            margin-bottom: 15px;
            width: calc(100% - 32px);
            text-align: center;
            outline: none;
        }

        .controls-list {
            text-align: left;
            margin: 20px auto;
            max-width: 380px;
            line-height: 1.8;
            font-size: 0.95em;
            color: #ddd;
        }

        .key {
            background: #ff8800;
            color: #000;
            padding: 2px 8px;
            border-radius: 4px;
            font-weight: bold;
            font-family: monospace;
        }

        #deploy-btn {
            background: #ff8800;
            color: #000;
            border: none;
            padding: 12px 30px;
            font-size: 1.25em;
            font-weight: bold;
            border-radius: 4px;
            cursor: pointer;
            margin-top: 10px;
            width: 100%;
            transition: background 0.15s ease;
        }
        #deploy-btn:hover {
            background: #e67a00;
        }

        /* Banner-Benachrichtigungen */
        #round-banner {
            position: absolute;
            top: 25%;
            left: 50%;
            transform: translate(-50%, -50%);
            z-index: 15;
            color: #ff8800;
            font-size: 3em;
            font-weight: 900;
            text-align: center;
            text-transform: uppercase;
            text-shadow: 2px 2px 10px #000;
            pointer-events: none;
            display: none;
        }

        /* Bestenliste / Scoreboard */
        #leaderboard {
            position: absolute;
            top: 20px;
            left: 20px;
            background: rgba(15, 15, 15, 0.85);
            border: 1px solid rgba(255, 136, 0, 0.4);
            border-radius: 6px;
            padding: 10px 15px;
            color: #fff;
            z-index: 10;
            width: 190px;
        }

        .leaderboard-title {
            font-size: 0.8em;
            color: #ff8800;
            text-transform: uppercase;
            font-weight: bold;
            margin-bottom: 6px;
            border-bottom: 1px solid rgba(255, 136, 0, 0.3);
            padding-bottom: 3px;
        }

        .leaderboard-row {
            display: flex;
            justify-content: space-between;
            font-size: 0.85em;
            margin-bottom: 3.5px;
        }

        /* HUD */
        #hud {
            position: absolute;
            bottom: 20px;
            left: 20px;
            right: 20px;
            pointer-events: none;
            z-index: 10;
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            color: #fff;
        }

        .hud-panel {
            background: rgba(10, 10, 10, 0.85);
            border: 1px solid rgba(255, 255, 255, 0.15);
            padding: 10px 20px;
            border-radius: 6px;
        }

        .stat-value {
            font-size: 2.2em;
            font-weight: bold;
            font-family: monospace;
            color: #ffaa33;
        }

        .stat-label {
            font-size: 0.8em;
            text-transform: uppercase;
            color: #999;
        }

        /* Kamera-Statusanzeige */
        #view-indicator {
            position: absolute;
            top: 20px;
            right: 120px;
            background: rgba(0,0,0,0.7);
            border: 1px solid rgba(255,255,255,0.2);
            color: #ff8800;
            padding: 6px 12px;
            border-radius: 4px;
            font-size: 0.8em;
            font-weight: bold;
            pointer-events: none;
            z-index: 10;
        }

        /* FPS-Anzeige */
        #fps-counter {
            position: absolute;
            top: 20px;
            right: 20px;
            background: rgba(15, 15, 15, 0.85);
            border: 1px solid rgba(255, 136, 0, 0.4);
            border-radius: 6px;
            padding: 6px 12px;
            color: #ffaa33;
            font-family: monospace;
            font-size: 0.9em;
            font-weight: bold;
            pointer-events: none;
            z-index: 10;
        }

        #weapon-indicator {
            position: absolute;
            bottom: 20px;
            left: 50%;
            transform: translateX(-50%);
            display: flex;
            gap: 15px;
        }

        .weapon-slot {
            background: rgba(10, 10, 10, 0.85);
            border: 2px solid rgba(255, 255, 255, 0.1);
            color: #666;
            padding: 6px 16px;
            border-radius: 4px;
            font-weight: bold;
            font-size: 0.85em;
            transition: all 0.2s ease;
        }

        .weapon-slot.active {
            border-color: #ff8800;
            color: #fff;
            box-shadow: 0 0 10px rgba(255, 136, 0, 0.2);
        }

        #damage-flash {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(220, 30, 30, 0.25);
            pointer-events: none;
            z-index: 5;
            opacity: 0;
            transition: opacity 0.1s ease-out;
        }

        #reload-indicator {
            position: absolute;
            top: 55%;
            left: 50%;
            transform: translate(-50%, -50%);
            color: #ffaa33;
            font-weight: bold;
            font-size: 1.3em;
            text-shadow: 2px 2px 4px #000;
            display: none;
            pointer-events: none;
            z-index: 10;
        }
    </style>

    <!-- CDN-SKRIPTE GEGEN LOKALE CORS-BLOCKE -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/three@0.128.0/examples/js/controls/PointerLockControls.js"></script>
</head>
<body>

    <div id="game-container">
        <div id="damage-flash"></div>
        <div id="crosshair"></div>
        <div id="reload-indicator">LÄDT NACH...</div>
        <div id="round-banner">SPIEL LÄUFT</div>

        <!-- Zielfernrohr -->
        <div id="scope-overlay">
            <div class="scope-line-h"></div>
            <div class="scope-line-v"></div>
        </div>

        <!-- Start-Bildschirm -->
        <div id="blocker">
            <div id="instructions">
                <h1>ONLINE LAN-ARENA</h1>
                <p style="color:#aaa">Gib deinen Namen ein, um beizutreten:</p>
                <input type="text" id="username-input" placeholder="Spielername" maxlength="15" />
                <button id="deploy-btn">KAMPF BEITRETEN</button>
                <div class="controls-list">
                    <div><span class="key">W</span> <span class="key">S</span> &nbsp; Vorwärts / Rückwärts laufen</div>
                    <div><span class="key">A</span> <span class="key">D</span> &nbsp; Nach links / rechts ausweichen</div>
                    <div><span class="key">Umschalt + W</span> &nbsp; <b>Rennen / Sprinten</b></div>
                    <div><span class="key">Leertaste</span> &nbsp; Springen</div>
                    <div><span class="key">V</span> &nbsp; <b>Sicht wechseln (1. / 3. Person)</b></div>
                    <div><span class="key">Linksklick</span> &nbsp; Schießen</div>
                    <div><span class="key">Rechtsklick</span> &nbsp; <b>Zielfernrohr halten (Scharfschütze)</b></div>
                    <div><span class="key">1</span> , <span class="key">2</span> , <span class="key">3</span> &nbsp; Waffe wählen (AK47, Pistole, Sniper)</div>
                </div>
            </div>
        </div>

        <!-- Bestenliste -->
        <div id="leaderboard">
            <div class="leaderboard-title">Aktive Spieler</div>
            <div id="leaderboard-list"></div>
        </div>

        <!-- Kamera-Anzeige -->
        <div id="view-indicator">EGO-PERSPEKTIVE</div>

        <!-- FPS-Anzeige -->
        <div id="fps-counter">-- FPS</div>

        <!-- HUD -->
        <div id="hud">
            <div class="hud-panel">
                <div class="stat-value" id="health-val">100</div>
                <div class="stat-label">Leben</div>
            </div>

            <div id="weapon-indicator">
                <div class="weapon-slot active" id="slot-1">1: AK-47</div>
                <div class="weapon-slot" id="slot-2">2: DESERT EAGLE</div>
                <div class="weapon-slot" id="slot-3">3: AWP SNIPER</div>
            </div>

            <div class="hud-panel">
                <div class="stat-value" id="ammo-val">30/120</div>
                <div class="stat-label">Munition</div>
            </div>
        </div>
    </div>

    <script>
        // --- WAFFEN-SPEZIFIKATIONEN ---
        var WEAPONS_DATA = {
            rifle: {
                name: 'AK-47',
                ammoMax: 30,
                reserveMax: 120,
                damage: 34,
                fireRate: 110,
                recoil: 0.05,
                reloadTime: 1700,
                automatic: true
            },
            pistol: {
                name: 'Desert Eagle',
                ammoMax: 7,
                reserveMax: 35,
                damage: 55,
                fireRate: 380,
                recoil: 0.13,
                reloadTime: 1200,
                automatic: false
            },
            sniper: {
                name: 'AWP Scharfschütze',
                ammoMax: 5,
                reserveMax: 15,
                damage: 100, // Direktes Ausschalten
                fireRate: 1500, // Verzögerung durch Repetieren
                recoil: 0.35,
                reloadTime: 2500,
                automatic: false
            }
        };

        // --- WEB-AUDIO TON-GENERATOR ---
        var audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        function playSynthSound(type) {
            if (audioCtx.state === 'suspended') audioCtx.resume();
            var osc = audioCtx.createOscillator();
            var gain = audioCtx.createGain();
            
            if (type === 'rifle') {
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(180, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(12, audioCtx.currentTime + 0.11);
                gain.gain.setValueAtTime(0.3, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.11);
                osc.connect(gain); gain.connect(audioCtx.destination);
                osc.start(); osc.stop(audioCtx.currentTime + 0.11);
            } else if (type === 'pistol') {
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(100, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(10, audioCtx.currentTime + 0.2);
                gain.gain.setValueAtTime(0.4, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.2);
                osc.connect(gain); gain.connect(audioCtx.destination);
                osc.start(); osc.stop(audioCtx.currentTime + 0.2);
            } else if (type === 'sniper') {
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(80, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(8, audioCtx.currentTime + 0.35);
                gain.gain.setValueAtTime(0.6, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.35);
                osc.connect(gain); gain.connect(audioCtx.destination);
                osc.start(); osc.stop(audioCtx.currentTime + 0.35);
            } else if (type === 'hit') {
                osc.type = 'sine';
                osc.frequency.setValueAtTime(150, audioCtx.currentTime);
                osc.frequency.linearRampToValueAtTime(30, audioCtx.currentTime + 0.08);
                gain.gain.setValueAtTime(0.2, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.08);
                osc.connect(gain); gain.connect(audioCtx.destination);
                osc.start(); osc.stop(audioCtx.currentTime + 0.08);
            } else if (type === 'reload') {
                osc.frequency.setValueAtTime(600, audioCtx.currentTime);
                gain.gain.setValueAtTime(0.04, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.08);
                osc.connect(gain); gain.connect(audioCtx.destination);
                osc.start(); osc.stop(audioCtx.currentTime + 0.08);
            } else if (type === 'jump') {
                osc.type = 'triangle';
                osc.frequency.setValueAtTime(200, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(120, audioCtx.currentTime + 0.15);
                gain.gain.setValueAtTime(0.08, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.15);
                osc.connect(gain); gain.connect(audioCtx.destination);
                osc.start(); osc.stop(audioCtx.currentTime + 0.15);
            }
        }

        // --- GLOBALE VARIABLEN ---
        var scene, camera, renderer, controls;
        var prevTime = performance.now();

        // FPS-Zähler
        var fps = 0;
        var frameCount = 0;
        var fpsLastTime = performance.now();

        // Lokales Spielerprofil (Browser-Speicher)
        var myName = localStorage.getItem('standoff_alias') || "ProfiSpieler_" + Math.floor(Math.random()*900 + 100);
        var myId = localStorage.getItem('standoff_net_id') || "ID_" + Math.random().toString(36).substr(2, 9);
        localStorage.setItem('standoff_net_id', myId);

        var myKills = parseInt(localStorage.getItem('standoff_lifetime_kills')) || 0;

        var isDeployed = false;
        var localPlayerState = {
            id: myId,
            name: myName,
            x: 0, y: 0, z: 0,
            yaw: 0,
            health: 100,
            kills: myKills,
            activeWeapon: 'rifle',
            shotCount: 0,
            damageEvents: [],
            resetHealth: false
        };

        var networkPlayers = {}; // id -> { data, mesh, labelEl, targetPos, targetYaw, localShotCount }
        var networkSyncInterval;

        var player = {
            position: new THREE.Vector3(0, 0, 0),
            velocity: new THREE.Vector3(),
            health: 100,
            isGrounded: true
        };

        var moveForward = false;
        var moveBackward = false;
        var moveLeft = false;
        var moveRight = false;
        var isSprinting = false;
        var isThirdPerson = false;
        var isScoped = false;

        var currentWeaponType = 'rifle';
        var weaponState = {
            rifle: { ammo: WEAPONS_DATA.rifle.ammoMax, reserve: WEAPONS_DATA.rifle.reserveMax },
            pistol: { ammo: WEAPONS_DATA.pistol.ammoMax, reserve: WEAPONS_DATA.pistol.reserveMax },
            sniper: { ammo: WEAPONS_DATA.sniper.ammoMax, reserve: WEAPONS_DATA.sniper.reserveMax }
        };
        var isReloading = false;
        var lastTimeFired = 0;
        var isMouseDown = false;

        var fpvGunGroup;
        var tpvPlayerModel;
        var collidableBoxes = [];
        var particles = [];
        var bulletTraces = [];

        // Spielername im Menü eintragen
        document.getElementById('username-input').value = myName;

        document.getElementById('deploy-btn').addEventListener('click', function() {
            var inputVal = document.getElementById('username-input').value.trim();
            if (inputVal.length > 0) {
                myName = inputVal;
                localStorage.setItem('standoff_alias', myName);
            }
            localPlayerState.name = myName;

            isDeployed = true;
            controls.lock();

            spawnFarAway();
            networkSyncInterval = setInterval(syncWithServer, 80);
        });

        init();
        animate();

        function init() {
            camera = new THREE.PerspectiveCamera(75, window.innerWidth / window.innerHeight, 0.1, 1000);
            
            scene = new THREE.Scene();
            scene.background = new THREE.Color('#dcd3c4');
            scene.fog = new THREE.FogExp2('#dcd3c4', 0.015);

            var ambient = new THREE.AmbientLight(0xffffff, 0.6);
            scene.add(ambient);

            var directional = new THREE.DirectionalLight(0xfff8ee, 1.3);
            directional.position.set(20, 35, 10);
            directional.castShadow = true;
            scene.add(directional);

            // Steuerung einrichten
            var blocker = document.getElementById('blocker');
            controls = new THREE.PointerLockControls(camera, document.body);

            controls.addEventListener('lock', function() {
                if (isDeployed) blocker.style.display = 'none';
            });
            controls.addEventListener('unlock', function() {
                blocker.style.display = 'flex';
            });

            scene.add(controls.getObject());

            buildTacticalMap();
            buildFpvViewmodel();
            buildTpvPlayerModel();

            setupControls();

            renderer = new THREE.WebGLRenderer({ antialias: true });
            renderer.setPixelRatio(window.devicePixelRatio);
            renderer.setSize(window.innerWidth, window.innerHeight);
            renderer.shadowMap.enabled = true;
            document.getElementById('game-container').appendChild(renderer.domElement);

            window.addEventListener('resize', onWindowResize);

            updateViewMode();
            updateHUD();
        }

        // --- ARENA AUFBAU ---
        function buildTacticalMap() {
            var groundGeo = new THREE.PlaneGeometry(80, 80);
            var groundMat = new THREE.MeshStandardMaterial({ color: '#bfa78a', roughness: 0.9 });
            var ground = new THREE.Mesh(groundGeo, groundMat);
            ground.rotation.x = -Math.PI / 2;
            ground.receiveShadow = true;
            scene.add(ground);

            // Außenwände
            createWall(0, 5, -40, 80, 10, 2, '#8e7960');
            createWall(0, 5, 40, 80, 10, 2, '#8e7960');
            createWall(-40, 5, 0, 2, 10, 80, '#8e7960');
            createWall(40, 5, 0, 2, 10, 80, '#8e7960');

            // Mittlere Deckungen
            createStructure(0, 5, 0, 14, 10, 4, '#aa9072');
            createStructure(0, 5, -10, 3, 10, 8, '#bfa78a');
            createStructure(0, 5, 10, 3, 10, 8, '#bfa78a');

            // Linke Passagen
            createStructure(-20, 4, -14, 8, 8, 8, '#a2886b');
            createStructure(-20, 4, 14, 8, 8, 8, '#a2886b');

            // Rechte Passagen
            createStructure(20, 4, -14, 8, 8, 8, '#a2886b');
            createStructure(20, 4, 14, 8, 8, 8, '#a2886b');

            // Holzkisten
            createCrate(-12, 1.25, 0, 2.5, 2.5, 2.5, '#8b5a2b');
            createCrate(12, 1.25, 0, 2.5, 2.5, 2.5, '#8b5a2b');

            createCrate(-15, 0.9, -24, 4, 1.8, 1, '#708090');
            createCrate(15, 0.9, -24, 4, 1.8, 1, '#708090');
            createCrate(-15, 0.9, 24, 4, 1.8, 1, '#708090');
            createCrate(15, 0.9, 24, 4, 1.8, 1, '#708090');
        }

        function createWall(x, y, z, w, h, d, colorHex) {
            var geo = new THREE.BoxGeometry(w, h, d);
            var mat = new THREE.MeshStandardMaterial({ color: colorHex, roughness: 0.8 });
            var mesh = new THREE.Mesh(geo, mat);
            mesh.position.set(x, y, z);
            mesh.castShadow = true;
            mesh.receiveShadow = true;
            scene.add(mesh);
            collidableBoxes.push(new THREE.Box3().setFromObject(mesh));
        }

        function createStructure(x, y, z, w, h, d, colorHex) {
            var geo = new THREE.BoxGeometry(w, h, d);
            var mat = new THREE.MeshStandardMaterial({ color: colorHex, roughness: 0.85 });
            var mesh = new THREE.Mesh(geo, mat);
            mesh.position.set(x, y, z);
            mesh.castShadow = true;
            mesh.receiveShadow = true;
            scene.add(mesh);
            collidableBoxes.push(new THREE.Box3().setFromObject(mesh));
        }

        function createCrate(x, y, z, w, h, d, colorHex) {
            var geo = new THREE.BoxGeometry(w, h, d);
            var mat = new THREE.MeshStandardMaterial({ color: colorHex, roughness: 0.7 });
            var mesh = new THREE.Mesh(geo, mat);
            mesh.position.set(x, y, z);
            mesh.castShadow = true;
            mesh.receiveShadow = true;
            scene.add(mesh);
            collidableBoxes.push(new THREE.Box3().setFromObject(mesh));
        }

        // --- SPIELERMODELLE GENERIEREN ---
        function buildFpvViewmodel() {
            fpvGunGroup = new THREE.Group();

            // AK-47
            var rifleGroup = new THREE.Group();
            rifleGroup.name = "rifle";
            var rBody = new THREE.Mesh(new THREE.BoxGeometry(0.05, 0.07, 0.35), new THREE.MeshStandardMaterial({ color: 0x1f1f1f }));
            var rBarrel = new THREE.Mesh(new THREE.CylinderGeometry(0.01, 0.01, 0.3), new THREE.MeshStandardMaterial({ color: 0x111111 }));
            rBarrel.rotation.x = Math.PI / 2;
            rBarrel.position.set(0, 0.01, -0.3);
            var rStock = new THREE.Mesh(new THREE.BoxGeometry(0.04, 0.08, 0.22), new THREE.MeshStandardMaterial({ color: 0x5c4033 }));
            rStock.position.set(0, -0.02, 0.22);
            rifleGroup.add(rBody, rBarrel, rStock);

            // Desert Eagle
            var deagleGroup = new THREE.Group();
            deagleGroup.name = "pistol";
            deagleGroup.visible = false;
            var dSlide = new THREE.Mesh(new THREE.BoxGeometry(0.045, 0.06, 0.25), new THREE.MeshStandardMaterial({ color: 0xcccccc, metalness: 0.8 }));
            var dGrip = new THREE.Mesh(new THREE.BoxGeometry(0.04, 0.08, 0.05), new THREE.MeshStandardMaterial({ color: 0x111111 }));
            dGrip.position.set(0, -0.06, 0.05); dGrip.rotation.x = -Math.PI / 10;
            deagleGroup.add(dSlide, dGrip);

            // Scharfschützengewehr (Sniper)
            var sniperGroup = new THREE.Group();
            sniperGroup.name = "sniper";
            sniperGroup.visible = false;
            var sBody = new THREE.Mesh(new THREE.BoxGeometry(0.055, 0.08, 0.45), new THREE.MeshStandardMaterial({ color: 0x2d4a22 }));
            var sBarrel = new THREE.Mesh(new THREE.CylinderGeometry(0.012, 0.012, 0.55), new THREE.MeshStandardMaterial({ color: 0x0a0a0a }));
            sBarrel.rotation.x = Math.PI/2; sBarrel.position.set(0, 0.01, -0.45);
            var sScope = new THREE.Mesh(new THREE.CylinderGeometry(0.015, 0.015, 0.18), new THREE.MeshStandardMaterial({ color: 0x111111 }));
            sScope.rotation.x = Math.PI/2; sScope.position.set(0, 0.06, -0.1);
            sniperGroup.add(sBody, sBarrel, sScope);

            fpvGunGroup.add(rifleGroup, deagleGroup, sniperGroup);
            fpvGunGroup.position.set(0.2, -0.16, -0.38);
            camera.add(fpvGunGroup);
        }

        function buildTpvPlayerModel() {
            tpvPlayerModel = new THREE.Group();

            var torso = new THREE.Mesh(new THREE.BoxGeometry(0.8, 1.2, 0.4), new THREE.MeshStandardMaterial({ color: 0x2244aa }));
            torso.position.y = 0.6; torso.castShadow = true; tpvPlayerModel.add(torso);

            var head = new THREE.Mesh(new THREE.SphereGeometry(0.3, 8, 8), new THREE.MeshStandardMaterial({ color: 0x222222 }));
            head.position.y = 1.4; tpvPlayerModel.add(head);

            var gunArm = new THREE.Mesh(new THREE.BoxGeometry(0.12, 0.12, 0.5), new THREE.MeshStandardMaterial({ color: 0x1a1a1a }));
            gunArm.position.set(0.45, 0.7, -0.2); tpvPlayerModel.add(gunArm);

            tpvPlayerModel.visible = false;
            scene.add(tpvPlayerModel);
        }

        function createNetworkModelInstance() {
            var group = new THREE.Group();

            var torso = new THREE.Mesh(new THREE.BoxGeometry(0.8, 1.2, 0.4), new THREE.MeshStandardMaterial({ color: 0xbb3322 }));
            torso.position.y = 0.6; torso.castShadow = true; group.add(torso);

            var head = new THREE.Mesh(new THREE.SphereGeometry(0.3, 8, 8), new THREE.MeshStandardMaterial({ color: 0xdd8844 }));
            head.position.y = 1.4; group.add(head);

            var mask = new THREE.Mesh(new THREE.BoxGeometry(0.2, 0.1, 0.22), new THREE.MeshBasicMaterial({ color: 0x111111 }));
            mask.position.set(0, 1.4, -0.22); group.add(mask);

            var gunArm = new THREE.Mesh(new THREE.BoxGeometry(0.12, 0.12, 0.5), new THREE.MeshStandardMaterial({ color: 0x222222 }));
            gunArm.position.set(0.45, 0.7, -0.2); group.add(gunArm);

            scene.add(group);
            return group;
        }

        // --- ENFERNTES RESPAWN-SYSTEM ---
        function spawnFarAway() {
            var bestPos = new THREE.Vector3(0, 0, 0);
            var maxMinDist = -1;

            for (var i = 0; i < 15; i++) {
                var testX = (Math.random() - 0.5) * 60;
                var testZ = (Math.random() - 0.5) * 60;
                var testPos = new THREE.Vector3(testX, 0, testZ);

                if (checkCollision(testPos)) continue;

                var minDist = 9999;
                var opponentFound = false;
                for (var id in networkPlayers) {
                    var opponentPos = networkPlayers[id].mesh.position;
                    var d = testPos.distanceTo(opponentPos);
                    minDist = Math.min(minDist, d);
                    opponentFound = true;
                }

                if (!opponentFound) {
                    player.position.copy(testPos);
                    return;
                }

                if (minDist > maxMinDist) {
                    maxMinDist = minDist;
                    bestPos.copy(testPos);
                }
            }

            if (maxMinDist < 5) {
                bestPos.set((Math.random() - 0.5) * 50, 0, (Math.random() - 0.5) * 50);
            }
            player.position.copy(bestPos);
        }

        // --- TASTEN-STEUERUNG ---
        function setupControls() {
            var onKeyDown = function(e) {
                if (!isDeployed) return;
                switch (e.code) {
                    case 'KeyW': moveForward = true; break;
                    case 'KeyS': moveBackward = true; break;
                    case 'KeyA': moveLeft = true; break;
                    case 'KeyD': moveRight = true; break;
                    case 'ShiftLeft':
                    case 'ShiftRight': isSprinting = true; break;
                    case 'Space':
                        if (player.isGrounded) {
                            player.velocity.y += 10.5;
                            player.isGrounded = false;
                            playSynthSound('jump');
                        }
                        break;
                    case 'KeyV':
                        isThirdPerson = !isThirdPerson;
                        updateViewMode();
                        break;
                    case 'KeyR':
                        reload();
                        break;
                    case 'Digit1': switchWeapon('rifle'); break;
                    case 'Digit2': switchWeapon('pistol'); break;
                    case 'Digit3': switchWeapon('sniper'); break;
                }
            };

            var onKeyUp = function(e) {
                switch (e.code) {
                    case 'KeyW': moveForward = false; break;
                    case 'KeyS': moveBackward = false; break;
                    case 'KeyA': moveLeft = false; break;
                    case 'KeyD': moveRight = false; break;
                    case 'ShiftLeft':
                    case 'ShiftRight': isSprinting = false; break;
                }
            };

            document.addEventListener('keydown', onKeyDown);
            document.addEventListener('keyup', onKeyUp);

            window.addEventListener('mousedown', function(e) {
                if (!controls.isLocked || !isDeployed) return;
                if (e.button === 0) {
                    isMouseDown = true;
                    handleShootingTrigger();
                } else if (e.button === 2) {
                    if (currentWeaponType === 'sniper') {
                        isScoped = true;
                        document.getElementById('scope-overlay').style.display = 'block';
                        fpvGunGroup.visible = false;
                    }
                }
            });

            window.addEventListener('mouseup', function(e) {
                if (e.button === 0) {
                    isMouseDown = false;
                } else if (e.button === 2) {
                    isScoped = false;
                    document.getElementById('scope-overlay').style.display = 'none';
                    if (!isThirdPerson) fpvGunGroup.visible = true;
                }
            });

            window.addEventListener('contextmenu', function(e) { e.preventDefault(); });
        }

        function updateViewMode() {
            var viewIndicator = document.getElementById('view-indicator');
            var rifle = fpvGunGroup.getObjectByName("rifle");
            var pistol = fpvGunGroup.getObjectByName("pistol");
            var sniper = fpvGunGroup.getObjectByName("sniper");

            if (isThirdPerson) {
                viewIndicator.innerText = "DRITTE-PERSON-ANSICHT";
                tpvPlayerModel.visible = true;
                fpvGunGroup.visible = false;
            } else {
                viewIndicator.innerText = "EGO-PERSPEKTIVE";
                tpvPlayerModel.visible = false;
                fpvGunGroup.visible = true;
                rifle.visible = (currentWeaponType === 'rifle');
                pistol.visible = (currentWeaponType === 'pistol');
                sniper.visible = (currentWeaponType === 'sniper');
            }
        }

        function switchWeapon(type) {
            if (currentWeaponType === type || isReloading) return;
            currentWeaponType = type;

            document.getElementById('slot-1').classList.remove('active');
            document.getElementById('slot-2').classList.remove('active');
            document.getElementById('slot-3').classList.remove('active');

            if (type === 'rifle') document.getElementById('slot-1').classList.add('active');
            if (type === 'pistol') document.getElementById('slot-2').classList.add('active');
            if (type === 'sniper') document.getElementById('slot-3').classList.add('active');

            isScoped = false;
            document.getElementById('scope-overlay').style.display = 'none';

            playSynthSound('reload');
            updateViewMode();
            updateHUD();
        }

        function handleShootingTrigger() {
            if (!isMouseDown || !controls.isLocked || !isDeployed) return;

            var now = performance.now();
            var config = WEAPONS_DATA[currentWeaponType];

            if (now - lastTimeFired >= config.fireRate) {
                shoot();
                lastTimeFired = now;
            }

            if (config.automatic) {
                setTimeout(handleShootingTrigger, config.fireRate);
            }
        }

        // --- SCHIESS-PHYSIK ---
        function shoot() {
            var currentWeapon = weaponState[currentWeaponType];
            var config = WEAPONS_DATA[currentWeaponType];

            if (currentWeapon.ammo <= 0) {
                reload();
                return;
            }

            currentWeapon.ammo--;
            updateHUD();

            if (!isThirdPerson && !isScoped) {
                fpvGunGroup.position.z += config.recoil;
                fpvGunGroup.rotation.x -= config.recoil * 0.9;
                createMuzzleFlash();
            }
            playSynthSound(currentWeaponType);

            localPlayerState.shotCount++;

            var raycaster = new THREE.Raycaster();
            raycaster.setFromCamera(new THREE.Vector2(0, 0), camera);

            var targetPool = [];
            collidableBoxes.forEach(function(box) {
                var size = new THREE.Vector3(); var center = new THREE.Vector3();
                box.getSize(size); box.getCenter(center);
                var tempMesh = new THREE.Mesh(new THREE.BoxGeometry(size.x, size.y, size.z));
                tempMesh.position.copy(center); tempMesh.updateMatrixWorld();
                tempMesh.isObstacle = true;
                targetPool.push(tempMesh);
            });

            for (var id in networkPlayers) {
                var opp = networkPlayers[id];
                var oppHitTarget = new THREE.Mesh(new THREE.CylinderGeometry(0.6, 0.6, 2.2, 8));
                oppHitTarget.position.copy(opp.mesh.position);
                oppHitTarget.position.y += 1.1;
                oppHitTarget.updateMatrixWorld();
                oppHitTarget.isPlayerHit = true;
                oppHitTarget.playerIdRef = id;
                targetPool.push(oppHitTarget);
            }

            var intersects = raycaster.intersectObjects(targetPool, true);
            var originPoint = isThirdPerson ? tpvPlayerModel.position.clone().add(new THREE.Vector3(0.45, 1.1, -0.2)) : fpvGunGroup.getWorldPosition(new THREE.Vector3());

            if (intersects.length > 0) {
                var hit = intersects[0];
                createBulletTrace(originPoint, hit.point);

                if (hit.object.isPlayerHit) {
                    var targetId = hit.object.playerIdRef;
                    var targetPrevHealth = networkPlayers[targetId] ? networkPlayers[targetId].data.health : 100;
                    var damageDealt = config.damage;
                    
                    localPlayerState.damageEvents.push({
                        targetId: targetId,
                        damage: damageDealt
                    });

                    // Schnelle Treffer- und Abschuss-Vorhersage
                    if (targetPrevHealth > 0 && (targetPrevHealth - damageDealt) <= 0) {
                        localPlayerState.kills++;
                        localStorage.setItem('standoff_lifetime_kills', localPlayerState.kills);
                        displayRoundBanner("ELIMINIERT: " + networkPlayers[targetId].data.name.toUpperCase());
                    }
                    
                    playSynthSound('hit');
                    createHitParticles(hit.point, 0xff0000, 10);
                } else {
                    createHitParticles(hit.point, 0xdfcfb2, 6);
                }
            } else {
                var targetPoint = new THREE.Vector3();
                raycaster.ray.at(80, targetPoint);
                createBulletTrace(originPoint, targetPoint);
            }
        }

        function createMuzzleFlash() {
            var flash = new THREE.Mesh(new THREE.SphereGeometry(0.045, 4, 4), new THREE.MeshBasicMaterial({ color: 0xffcc33 }));
            flash.position.set(0.2, -0.14, -0.75);
            camera.add(flash);
            setTimeout(function() { camera.remove(flash); }, 40);
        }

        function createBulletTrace(from, to) {
            var geo = new THREE.BufferGeometry().setFromPoints([from, to]);
            var mat = new THREE.LineBasicMaterial({ color: 0xfffae0, transparent: true, opacity: 0.8 });
            var line = new THREE.Line(geo, mat);
            scene.add(line);
            bulletTraces.push({ line: line, age: 0, maxAge: 0.08 });
        }

        function createHitParticles(pos, color, count) {
            for (var i = 0; i < count; i++) {
                var p = new THREE.Mesh(new THREE.BoxGeometry(0.08, 0.08, 0.08), new THREE.MeshBasicMaterial({ color: color }));
                p.position.copy(pos);
                scene.add(p);
                particles.push({
                    mesh: p,
                    velocity: new THREE.Vector3((Math.random() - 0.5) * 5, Math.random() * 4 + 1, (Math.random() - 0.5) * 5),
                    age: 0,
                    maxAge: 0.4 + Math.random() * 0.3
                });
            }
        }

        function reload() {
            var currentWeapon = weaponState[currentWeaponType];
            var config = WEAPONS_DATA[currentWeaponType];

            if (isReloading || currentWeapon.ammo === config.ammoMax || currentWeapon.reserve <= 0) return;

            isReloading = true;
            document.getElementById('reload-indicator').style.display = 'block';
            playSynthSound('reload');

            setTimeout(function() {
                var amountNeeded = config.ammoMax - currentWeapon.ammo;
                var transferred = Math.min(amountNeeded, currentWeapon.reserve);
                currentWeapon.ammo += transferred;
                currentWeapon.reserve -= transferred;

                isReloading = false;
                document.getElementById('reload-indicator').style.display = 'none';
                updateHUD();
            }, config.reloadTime);
        }

        // --- AUSSCHEIDUNGS-ZYKLUS ---
        function registerLocalDeath() {
            isDeployed = false;
            controls.unlock();

            var blocker = document.getElementById('blocker');
            var instructions = document.getElementById('instructions');
            blocker.style.display = 'flex';

            instructions.innerHTML = `
                <h1 style="color:#ff3333">DU WURDEST ELIMINIERT</h1>
                <p>Bereite dich auf den Wiedereinstieg vor.</p>
                <button id="redeploy-btn" style="background:#ff8800; color:#000; padding:12px 30px; font-weight:bold; border:none; border-radius:4px; font-size:1.1em; cursor:pointer; width:100%;">ERNEUT EINSTEIGEN</button>
            `;

            document.getElementById('redeploy-btn').addEventListener('click', function() {
                localPlayerState.resetHealth = true;
                player.health = 100;
                localPlayerState.health = 100;
                
                weaponState.rifle.ammo = WEAPONS_DATA.rifle.ammoMax;
                weaponState.pistol.ammo = WEAPONS_DATA.pistol.ammoMax;
                weaponState.sniper.ammo = WEAPONS_DATA.sniper.ammoMax;

                isDeployed = true;
                controls.lock();
                spawnFarAway();
                updateHUD();
            });
        }

        function damagePlayer(amount) {
            player.health = Math.max(0, player.health - amount);
            playSynthSound('hit');
            updateHUD();

            var flash = document.getElementById('damage-flash');
            flash.style.opacity = '1';
            setTimeout(function() { flash.style.opacity = '0'; }, 150);

            if (player.health <= 0) {
                registerLocalDeath();
            }
        }

        // --- COLLISIONSPRÜFUNG ---
        function checkCollision(pos) {
            var pRadius = 0.55;
            var playerBox = new THREE.Box3(
                new THREE.Vector3(pos.x - pRadius, 0, pos.z - pRadius),
                new THREE.Vector3(pos.x + pRadius, 3.2, pos.z + pRadius)
            );

            if (pos.x < -39 || pos.x > 39 || pos.z < -39 || pos.z > 39) return true;

            for (var i = 0; i < collidableBoxes.length; i++) {
                if (playerBox.intersectsBox(collidableBoxes[i])) {
                    return true;
                }
            }
            return false;
        }

        // --- HTTP-SYNCHRONISIERUNG ---
        function syncWithServer() {
            localPlayerState.x = player.position.x;
            localPlayerState.y = player.position.y;
            localPlayerState.z = player.position.z;
            localPlayerState.health = player.health;

            var dir = new THREE.Vector3();
            camera.getWorldDirection(dir);
            localPlayerState.yaw = Math.atan2(dir.x, dir.z);
            localPlayerState.activeWeapon = currentWeaponType;

            var payload = JSON.stringify(localPlayerState);

            localPlayerState.damageEvents = [];
            localPlayerState.resetHealth = false;

            fetch('index.php?api=1', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: payload
            })
            .then(function(res) { return res.json(); })
            .then(function(db) {
                processServerDatabase(db);
            })
            .catch(function(err) {
                console.error("Verbindung zur LAN-Schnittstelle verloren: ", err);
            });
        }

        function processServerDatabase(db) {
            var leaderboardHtml = '';
            var activeIds = {};

            // Spieler nach Kills sortieren
            var sortedList = Object.keys(db).map(function(k) { return db[k]; });
            sortedList.sort(function(a, b) { return (b.kills || 0) - (a.kills || 0); });

            sortedList.forEach(function(pData) {
                leaderboardHtml += `
                    <div class="leaderboard-row">
                        <span style="max-width:110px; overflow:hidden; text-overflow:ellipsis;">${pData.name}</span>
                        <span style="font-weight:bold; color:#ff8800">${pData.kills || 0} K</span>
                    </div>
                `;
            });
            document.getElementById('leaderboard-list').innerHTML = leaderboardHtml;

            for (var key in db) {
                if (key === myId) {
                    var serverMe = db[key];
                    if (serverMe.health < player.health) {
                        damagePlayer(player.health - serverMe.health);
                    }
                    continue;
                }

                var netData = db[key];
                activeIds[key] = true;

                if (!networkPlayers[key]) {
                    var mesh = createNetworkModelInstance();
                    
                    var label = document.createElement('div');
                    label.className = 'player-label';
                    label.innerText = netData.name;
                    document.getElementById('game-container').appendChild(label);

                    networkPlayers[key] = {
                        data: netData,
                        mesh: mesh,
                        labelEl: label,
                        targetPos: new THREE.Vector3(netData.x, netData.y, netData.z),
                        targetYaw: netData.yaw,
                        localShotCount: netData.shotCount || 0
                    };
                } else {
                    var op = networkPlayers[key];
                    op.data = netData;
                    op.targetPos.set(netData.x, netData.y, netData.z);
                    op.targetYaw = netData.yaw;

                    if (netData.shotCount > op.localShotCount) {
                        var opponentBarrel = op.mesh.position.clone().add(new THREE.Vector3(0.45, 1.1, -0.2));
                        var directionVector = new THREE.Vector3(Math.sin(netData.yaw), 0, Math.cos(netData.yaw));
                        var lineEnd = opponentBarrel.clone().addScaledVector(directionVector, 30);
                        createBulletTrace(opponentBarrel, lineEnd);
                        playSynthSound(netData.activeWeapon || 'rifle');

                        op.localShotCount = netData.shotCount;
                    }
                }
            }

            for (var oldId in networkPlayers) {
                if (!activeIds[oldId]) {
                    scene.remove(networkPlayers[oldId].mesh);
                    networkPlayers[oldId].labelEl.remove();
                    delete networkPlayers[oldId];
                }
            }
        }

        function displayRoundBanner(text) {
            var banner = document.getElementById('round-banner');
            banner.innerText = text;
            banner.style.display = 'block';
            setTimeout(function() { banner.style.display = 'none'; }, 2000);
        }

        // --- FRAME UPDATES ---
        function animate() {
            requestAnimationFrame(animate);

            var time = performance.now();
            var delta = (time - prevTime) / 1000;
            prevTime = time;

            // ========================================================================
            // FPS-ANZEIGE BERECHNEN
            // ========================================================================
            frameCount++;
            if (time >= fpsLastTime + 1000) {
                fps = Math.round((frameCount * 1000) / (time - fpsLastTime));
                document.getElementById('fps-counter').innerText = fps + " FPS";
                frameCount = 0;
                fpsLastTime = time;
            }

            if (isDeployed) {
                player.velocity.x -= player.velocity.x * 10.0 * delta;
                player.velocity.z -= player.velocity.z * 10.0 * delta;
                player.velocity.y -= 9.8 * 3.4 * delta;

                var cameraDir = new THREE.Vector3();
                camera.getWorldDirection(cameraDir);
                cameraDir.y = 0; cameraDir.normalize();

                var cameraRight = new THREE.Vector3();
                cameraRight.crossVectors(camera.up, cameraDir).normalize();

                var moveVec = new THREE.Vector3(0, 0, 0);

                if (controls.isLocked) {
                    if (moveForward) moveVec.add(cameraDir);
                    if (moveBackward) moveVec.sub(cameraDir);
                    if (moveLeft) moveVec.add(cameraRight);
                    if (moveRight) moveVec.sub(cameraRight);
                    moveVec.normalize();

                    var currentSpeed = 5.2;
                    if (isSprinting && moveForward) {
                        currentSpeed = 9.5;
                        if (!isScoped) camera.fov += (83 - camera.fov) * 0.1;
                    } else {
                        if (!isScoped) camera.fov += (75 - camera.fov) * 0.1;
                    }

                    if (isScoped) {
                        camera.fov += (20 - camera.fov) * 0.15;
                    }
                    camera.updateProjectionMatrix();

                    var deltaX = moveVec.x * currentSpeed * delta;
                    var deltaZ = moveVec.z * currentSpeed * delta;

                    var targetX = player.position.clone(); targetX.x += deltaX;
                    if (!checkCollision(targetX)) player.position.x = targetX.x;

                    var targetZ = player.position.clone(); targetZ.z += deltaZ;
                    if (!checkCollision(targetZ)) player.position.z = targetZ.z;

                    player.position.y += player.velocity.y * delta;
                    if (player.position.y < 0) {
                        player.position.y = 0;
                        player.velocity.y = 0;
                        player.isGrounded = true;
                    }

                    if (isThirdPerson) {
                        var backDir = cameraDir.clone().negate();
                        var playerEye = player.position.clone().add(new THREE.Vector3(0, 1.4, 0));
                        
                        var camRay = new THREE.Raycaster(playerEye, backDir);
                        var hitObjects = [];
                        collidableBoxes.forEach(function(box) {
                            var s = new THREE.Vector3(); var c = new THREE.Vector3();
                            box.getSize(s); box.getCenter(c);
                            var m = new THREE.Mesh(new THREE.BoxGeometry(s.x, s.y, s.z));
                            m.position.copy(c); m.updateMatrixWorld();
                            hitObjects.push(m);
                        });

                        var camIntersects = camRay.intersectObjects(hitObjects, true);
                        var optimalDistance = 3.6;
                        for (var i = 0; i < camIntersects.length; i++) {
                            if (camIntersects[i].distance < optimalDistance) {
                                optimalDistance = Math.max(0.6, camIntersects[i].distance - 0.2);
                            }
                        }

                        var targetCamPos = playerEye.clone().addScaledVector(backDir, optimalDistance);
                        targetCamPos.y += 0.8 * (optimalDistance / 3.6);
                        camera.position.copy(targetCamPos);

                        tpvPlayerModel.position.copy(player.position);
                        var yawAngle = Math.atan2(cameraDir.x, cameraDir.z);
                        tpvPlayerModel.rotation.y = yawAngle + Math.PI;
                    } else {
                        camera.position.copy(player.position);
                        camera.position.y += 1.6;

                        if (!isScoped) {
                            fpvGunGroup.position.z += (-0.38 - fpvGunGroup.position.z) * 12 * delta;
                            fpvGunGroup.rotation.x += (0 - fpvGunGroup.rotation.x) * 12 * delta;
                        }
                    }
                } else {
                    camera.position.copy(player.position);
                    camera.position.y += 1.6;
                }
            } else {
                camera.position.copy(player.position);
                camera.position.y += 1.6;
            }

            // Andere Spieler interpolieren (Slicker Bewegungsverlauf)
            for (var id in networkPlayers) {
                var op = networkPlayers[id];
                op.mesh.position.lerp(op.targetPos, 0.22);
                op.mesh.rotation.y = THREE.MathUtils.lerp(op.mesh.rotation.y, op.targetYaw + Math.PI, 0.22);

                var screenPos = op.mesh.position.clone();
                screenPos.y += 2.1;
                screenPos.project(camera);

                if (screenPos.z > 1) {
                    op.labelEl.style.display = 'none';
                } else {
                    op.labelEl.style.display = 'block';
                    var screenX = (screenPos.x *  .5 + .5) * window.innerWidth;
                    var screenY = (screenPos.y * -.5 + .5) * window.innerHeight;
                    op.labelEl.style.left = screenX + 'px';
                    op.labelEl.style.top = screenY + 'px';
                }
            }

            // Partikel aktualisieren
            for (var i = particles.length - 1; i >= 0; i--) {
                var p = particles[i];
                p.age += delta;
                p.mesh.position.addScaledVector(p.velocity, delta);
                p.velocity.y -= 9.8 * delta;
                if (p.age >= p.maxAge) {
                    scene.remove(p.mesh);
                    particles.splice(i, 1);
                }
            }

            // Schussspuren aktualisieren
            for (var i = bulletTraces.length - 1; i >= 0; i--) {
                var t = bulletTraces[i];
                t.age += delta;
                if (t.age >= t.maxAge) {
                    scene.remove(t.line);
                    bulletTraces.splice(i, 1);
                }
            }

            renderer.render(scene, camera);
        }

        function onWindowResize() {
            camera.aspect = window.innerWidth / window.innerHeight;
            camera.updateProjectionMatrix();
            renderer.setSize(window.innerWidth, window.innerHeight);
        }

        function updateHUD() {
            document.getElementById('health-val').innerText = player.health;
            var currentWeapon = weaponState[currentWeaponType];
            document.getElementById('ammo-val').innerText = currentWeapon.ammo + "/" + currentWeapon.reserve;
        }
    </script>
</body>
</html>