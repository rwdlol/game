<?php
// ============================================================================
// EIGNER PHP-STATE-BROKER (DATENBANK-ERSATZ FÜR LOKALES NETZWERK)
// ============================================================================
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    $stateFile = __DIR__ . '/game_state.json';
    
    $fp = fopen($stateFile, 'c+');
    $data = [];
    
    if ($fp && flock($fp, LOCK_EX)) {
        $size = filesize($stateFile);
        if ($size > 0) {
            $content = fread($fp, $size);
            $data = json_decode($content, true) ?: [];
        }
        
        $now = time();
        
        foreach ($data as $id => $p) {
            if (!isset($p['lastSeen']) || ($now - $p['lastSeen'] > 4)) {
                unset($data[$id]);
            }
        }
        
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            if ($input && isset($input['id'])) {
                $playerId = $input['id'];
                $input['lastSeen'] = $now;
                
                if (isset($input['damageEvents']) && is_array($input['damageEvents'])) {
                    foreach ($input['damageEvents'] as $evt) {
                        $targetId = $evt['targetId'];
                        $dmg = $evt['damage'];
                        if (isset($data[$targetId])) {
                            $data[$targetId]['health'] = max(0, ($data[$targetId]['health'] ?? 100) - $dmg);
                        }
                    }
                }
                
                if (isset($data[$playerId]) && !isset($input['resetHealth'])) {
                    if (isset($data[$playerId]['health'])) {
                        $input['health'] = min($input['health'], $data[$playerId]['health']);
                    }
                }
                
                unset($input['damageEvents']);
                unset($input['resetHealth']);
                
                $data[$playerId] = $input;
            }
        }
        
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
        /* CSS Theme Variablen-System */
        :root {
            --brand-primary: #ff6a00;
            --brand-primary-glow: rgba(255, 106, 0, 0.25);
            --ease-out-expo: cubic-bezier(0.16, 1, 0.3, 1);
            
            /* Standardmäßig Hell-Modus */
            --bg-body: #f1f5f9;
            --text-body: #0f172a;
            --bg-glass: rgba(255, 255, 255, 0.85);
            --border-glass: rgba(15, 23, 42, 0.08);
            --box-shadow: 0 10px 30px rgba(15, 23, 42, 0.1);
        }

        body.dark-theme {
            --bg-body: #080a10;
            --text-body: #f1f5f9;
            --bg-glass: rgba(15, 23, 42, 0.85);
            --border-glass: rgba(255, 255, 255, 0.08);
            --box-shadow: 0 10px 30px rgba(0, 0, 0, 0.5);
        }

        body, html {
            margin: 0;
            padding: 0;
            overflow: hidden;
            width: 100%;
            height: 100%;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            user-select: none;
            background-color: var(--bg-body);
            color: var(--text-body);
            transition: background-color 0.3s ease;
        }

        #game-container {
            width: 100%;
            height: 100%;
            position: relative;
        }

        #vignette-overlay {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            background: radial-gradient(circle, transparent 60%, rgba(15, 23, 42, 0.3) 100%);
            pointer-events: none;
            z-index: 2;
        }

        /* Dynamisches Fadenkreuz mit Hitmarker-Visualisierung */
        #crosshair-container {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            pointer-events: none;
            z-index: 10;
        }

        #crosshair {
            width: 16px;
            height: 16px;
            position: relative;
            transition: transform 0.15s var(--ease-out-expo);
        }

        #crosshair.sprinting {
            transform: scale(1.6);
        }

        .crosshair-line {
            position: absolute;
            background: currentColor;
            box-shadow: 0 0 4px rgba(255, 255, 255, 0.8);
            border-radius: 1px;
        }

        .ch-top { top: -6px; left: 7px; width: 2px; height: 5px; }
        .ch-bottom { bottom: -6px; left: 7px; width: 2px; height: 5px; }
        .ch-left { left: -6px; top: 7px; width: 5px; height: 2px; }
        .ch-right { right: -6px; top: 7px; width: 5px; height: 2px; }
        .ch-dot { top: 7px; left: 7px; width: 2px; height: 2px; background: currentColor; }

        #hitmarker {
            position: absolute;
            top: 50%;
            left: 50%;
            width: 24px;
            height: 24px;
            transform: translate(-50%, -50%) rotate(45deg);
            pointer-events: none;
            opacity: 0;
            transition: opacity 0.1s ease-out, transform 0.1s var(--ease-out-expo);
        }

        #hitmarker.active {
            opacity: 1;
            transform: translate(-50%, -50%) rotate(45deg) scale(1.15);
        }

        .hm-line {
            position: absolute;
            background: #ef4444;
            box-shadow: 0 0 6px rgba(239, 68, 68, 0.6);
        }
        .hm-1 { top: 0; left: 11px; width: 2px; height: 7px; }
        .hm-2 { bottom: 0; left: 11px; width: 2px; height: 7px; }
        .hm-3 { left: 0; top: 11px; width: 7px; height: 2px; }
        .hm-4 { right: 0; top: 11px; width: 7px; height: 2px; }

        /* Scharfschützen-Zielfernrohr */
        #scope-overlay {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            pointer-events: none;
            z-index: 8;
            display: none;
            background: radial-gradient(circle at center, transparent 32%, #090d16 68%);
            backdrop-filter: blur(2px);
        }
        .scope-line-h {
            position: absolute;
            top: 50%; left: 0; width: 100%; height: 1px;
            background: rgba(255, 255, 255, 0.35);
        }
        .scope-line-v {
            position: absolute;
            left: 50%; top: 0; width: 1px; height: 100%;
            background: rgba(255, 255, 255, 0.35);
        }
        .scope-lens-reflection {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            background: radial-gradient(circle at 75% 25%, rgba(0, 229, 255, 0.08) 0%, transparent 60%);
        }

        /* Namensschilder über den Spielern */
        .player-label {
            position: absolute;
            color: #ffffff;
            background: rgba(15, 23, 42, 0.9);
            border: 1px solid rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(8px);
            padding: 4px 12px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.03em;
            transform: translate(-50%, -100%);
            pointer-events: none;
            z-index: 9;
            white-space: nowrap;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.3);
            transition: opacity 0.15s ease;
        }

        /* Startbildschirm (Glassmorphism) */
        #blocker {
            position: absolute;
            width: 100%;
            height: 100%;
            background-color: var(--bg-body);
            backdrop-filter: blur(15px);
            color: var(--text-body);
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            z-index: 100;
            text-align: center;
            transition: opacity 0.3s ease;
        }

        #instructions {
            background: var(--bg-glass);
            padding: 35px 45px;
            border-radius: 16px;
            border: 1px solid var(--border-glass);
            box-shadow: var(--box-shadow), 0 0 40px rgba(255, 106, 0, 0.05);
            max-width: 500px;
            width: 80%;
        }

        h1 {
            font-size: 1.8em;
            font-weight: 800;
            letter-spacing: 0.1em;
            text-transform: uppercase;
            margin-bottom: 20px;
            background: linear-gradient(135deg, var(--text-body) 30%, var(--brand-primary) 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .lobby-row {
            display: flex;
            gap: 12px;
            margin-bottom: 20px;
        }

        input[type="text"], select {
            background: rgba(15, 23, 42, 0.04);
            border: 1px solid var(--border-glass);
            color: var(--text-body);
            padding: 14px 18px;
            font-size: 1.05em;
            border-radius: 8px;
            outline: none;
            transition: all 0.2s var(--ease-out-expo);
            box-sizing: border-box;
        }

        input[type="text"]:focus, select:focus {
            border-color: var(--brand-primary);
            box-shadow: 0 0 15px var(--brand-primary-glow);
            background: var(--bg-glass);
        }

        #username-input {
            flex: 2;
        }

        #country-input {
            flex: 1;
        }

        /* Segmented Control Theme Selector */
        .theme-selector {
            display: flex;
            background: rgba(15, 23, 42, 0.05);
            border-radius: 8px;
            padding: 4px;
            margin-bottom: 20px;
            border: 1px solid var(--border-glass);
        }

        .theme-btn {
            flex: 1;
            background: transparent;
            border: none;
            padding: 10px;
            color: var(--text-body);
            font-weight: 700;
            font-size: 0.9em;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.25s var(--ease-out-expo);
        }

        .theme-btn.active {
            background: var(--bg-glass);
            box-shadow: 0 2px 8px rgba(0,0,0,0.05);
            color: var(--brand-primary);
        }

        .controls-list {
            text-align: left;
            margin: 20px auto;
            max-width: 420px;
            line-height: 1.8;
            font-size: 0.85em;
            color: var(--text-body);
            opacity: 0.85;
            border-top: 1px solid var(--border-glass);
            padding-top: 15px;
        }

        .key {
            background: rgba(15, 23, 42, 0.08);
            color: var(--text-body);
            padding: 2px 6px;
            border-radius: 4px;
            font-weight: 600;
            font-family: monospace;
            border-bottom: 2px solid rgba(15, 23, 42, 0.2);
        }

        #deploy-btn {
            background: var(--brand-primary);
            color: #ffffff;
            border: none;
            padding: 14px 32px;
            font-size: 1.1em;
            font-weight: 800;
            letter-spacing: 0.05em;
            border-radius: 8px;
            cursor: pointer;
            width: 100%;
            transition: all 0.2s var(--ease-out-expo);
        }

        #deploy-btn:hover {
            background: #ff7b00;
            box-shadow: 0 0 20px rgba(255, 106, 0, 0.35);
        }

        #deploy-btn:active {
            transform: scale(0.97);
        }

        /* Banner-Benachrichtigungen */
        #round-banner {
            position: absolute;
            top: 25%;
            left: 50%;
            transform: translate(-50%, -50%);
            z-index: 15;
            color: #ef4444;
            font-size: 2.2em;
            font-weight: 900;
            text-align: center;
            text-transform: uppercase;
            text-shadow: 0 2px 10px rgba(255, 255, 255, 0.8);
            letter-spacing: 0.15em;
            pointer-events: none;
            display: none;
            animation: bannerPulse 0.3s var(--ease-out-expo) forwards;
        }

        @keyframes bannerPulse {
            0% { transform: translate(-50%, -50%) scale(0.85); opacity: 0; }
            100% { transform: translate(-50%, -50%) scale(1); opacity: 1; }
        }

        /* Bestenliste */
        #leaderboard {
            position: absolute;
            top: 24px;
            left: 24px;
            background: var(--bg-glass);
            border: 1px solid var(--border-glass);
            backdrop-filter: blur(12px);
            border-radius: 12px;
            padding: 16px 20px;
            color: var(--text-body);
            z-index: 10;
            width: 220px;
            box-shadow: var(--box-shadow);
        }

        .leaderboard-title {
            font-size: 0.75em;
            color: var(--brand-primary);
            text-transform: uppercase;
            font-weight: 800;
            letter-spacing: 0.1em;
            margin-bottom: 12px;
            border-bottom: 1px solid var(--border-glass);
            padding-bottom: 6px;
        }

        .leaderboard-row {
            display: flex;
            justify-content: space-between;
            font-size: 0.85em;
            margin-bottom: 6px;
            color: var(--text-body);
        }

        /* HUD Aufbau */
        #hud {
            position: absolute;
            bottom: 24px;
            left: 24px;
            right: 24px;
            pointer-events: none;
            z-index: 10;
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            color: #fff;
        }

        .hud-panel {
            background: var(--bg-glass);
            border: 1px solid var(--border-glass);
            backdrop-filter: blur(12px);
            padding: 16px 24px;
            border-radius: 12px;
            box-shadow: var(--box-shadow);
            transition: transform 0.1s var(--ease-out-expo);
        }

        .stat-value {
            font-size: 2.4em;
            font-weight: 800;
            font-family: system-ui, -apple-system, sans-serif;
            font-variant-numeric: tabular-nums;
            color: var(--text-body);
            letter-spacing: -0.02em;
        }

        .stat-label {
            font-size: 0.7em;
            text-transform: uppercase;
            color: var(--text-body);
            opacity: 0.7;
            letter-spacing: 0.08em;
            margin-top: 4px;
            font-weight: 700;
        }

        #view-indicator {
            position: absolute;
            top: 24px;
            right: 140px;
            background: var(--bg-glass);
            border: 1px solid var(--border-glass);
            backdrop-filter: blur(12px);
            color: var(--text-body);
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 0.75em;
            font-weight: 700;
            letter-spacing: 0.05em;
            pointer-events: none;
            z-index: 10;
        }

        #fps-counter {
            position: absolute;
            top: 24px;
            right: 24px;
            background: var(--bg-glass);
            border: 1px solid var(--border-glass);
            backdrop-filter: blur(12px);
            border-radius: 8px;
            padding: 8px 16px;
            color: #10b981;
            font-family: monospace;
            font-size: 0.85em;
            font-weight: 700;
            pointer-events: none;
            z-index: 10;
        }

        #weapon-indicator {
            position: absolute;
            bottom: 24px;
            left: 50%;
            transform: translateX(-50%);
            display: flex;
            gap: 12px;
            pointer-events: auto;
        }

        .weapon-slot {
            background: var(--bg-glass);
            border: 1px solid var(--border-glass);
            backdrop-filter: blur(12px);
            color: var(--text-body);
            opacity: 0.6;
            padding: 10px 20px;
            border-radius: 8px;
            font-weight: 800;
            font-size: 0.8em;
            letter-spacing: 0.05em;
            transition: all 0.25s var(--ease-out-expo);
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
            cursor: pointer;
        }

        .weapon-slot.active {
            border-color: var(--brand-primary);
            color: var(--brand-primary);
            opacity: 1;
            box-shadow: 0 0 15px var(--brand-primary-glow);
            transform: translateY(-4px);
        }

        .weapon-slot:active {
            transform: scale(0.95);
        }

        #damage-flash {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            background: radial-gradient(circle, transparent 30%, rgba(220, 38, 38, 0.3) 100%);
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
            color: var(--brand-primary);
            font-weight: 900;
            font-size: 1.1em;
            letter-spacing: 0.15em;
            text-shadow: 0 2px 8px rgba(0,0,0,0.2);
            display: none;
            pointer-events: none;
            z-index: 10;
            animation: flash 1s infinite alternate;
        }

        @keyframes flash {
            0% { opacity: 0.4; }
            100% { opacity: 1; }
        }
    </style>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/three@0.128.0/examples/js/controls/PointerLockControls.js"></script>
</head>
<body>

    <div id="game-container">
        <div id="vignette-overlay"></div>
        <div id="damage-flash"></div>
        
        <div id="crosshair-container">
            <div id="crosshair">
                <div class="crosshair-line ch-top"></div>
                <div class="crosshair-line ch-bottom"></div>
                <div class="crosshair-line ch-left"></div>
                <div class="crosshair-line ch-right"></div>
                <div class="crosshair-line ch-dot"></div>
            </div>
            <div id="hitmarker">
                <div class="hm-line hm-1"></div>
                <div class="hm-line hm-2"></div>
                <div class="hm-line hm-3"></div>
                <div class="hm-line hm-4"></div>
            </div>
        </div>

        <div id="reload-indicator">LÄDT NACH...</div>
        <div id="round-banner">SPIEL LÄUFT</div>

        <div id="scope-overlay">
            <div class="scope-line-h"></div>
            <div class="scope-line-v"></div>
            <div class="scope-lens-reflection"></div>
        </div>

        <div id="blocker">
            <div id="instructions">
                <h1>Online LAN Arena</h1>
                
                <div class="theme-selector">
                    <button class="theme-btn active" id="theme-light-btn" onclick="toggleTheme(false)">LIGHT MODE</button>
                    <button class="theme-btn" id="theme-dark-btn" onclick="toggleTheme(true)">DARK MODE</button>
                </div>

                <div class="lobby-row">
                    <input type="text" id="username-input" placeholder="Spielername" maxlength="15" />
                    
                    <select id="country-input">
                        <option value="🇩🇪">🇩🇪 DE</option>
                        <option value="🇦🇹">🇦🇹 AT</option>
                        <option value="🇨🇭">🇨🇭 CH</option>
                        <option value="🇺🇸">🇺🇸 US</option>
                        <option value="🇬🇧">🇬🇧 UK</option>
                        <option value="🇫🇷">🇫🇷 FR</option>
                        <option value="🇳🇱">🇳🇱 NL</option>
                        <option value="🇵🇱">🇵🇱 PL</option>
                        <option value="🇪🇸">🇪🇸 ES</option>
                        <option value="🇮🇹">🇮🇹 IT</option>
                        <option value="🇨🇦">🇨🇦 CA</option>
                    </select>
                </div>

                <button id="deploy-btn">KAMPF BEITRETEN</button>
                <div class="controls-list">
                    <div><span class="key">W</span> <span class="key">S</span> &nbsp; Vorwärts / Rückwärts laufen</div>
                    <div><span class="key">A</span> <span class="key">D</span> &nbsp; Nach links / rechts ausweichen</div>
                    <div><span class="key">Umschalt</span> &nbsp; <b>Rennen / Sprinten</b></div>
                    <div><span class="key">Leertaste</span> &nbsp; Springen</div>
                    <div><span class="key">V</span> &nbsp; <b>Sicht wechseln (1. / 3. Person)</b></div>
                    <div><span class="key">Linksklick</span> &nbsp; Schießen</div>
                    <div><span class="key">Rechtsklick</span> &nbsp; <b>Zielfernrohr halten (Scharfschütze)</b></div>
                    <div><span class="key">1</span> , <span class="key">2</span> , <span class="key">3</span> &nbsp; Waffe wählen</div>
                </div>
            </div>
        </div>

        <div id="leaderboard">
            <div class="leaderboard-title">Aktive Spieler</div>
            <div id="leaderboard-list"></div>
        </div>

        <div id="view-indicator">EGO-PERSPEKTIVE</div>
        <div id="fps-counter">-- FPS</div>

        <div id="hud">
            <div class="hud-panel" id="health-panel">
                <div class="stat-value" id="health-val">100</div>
                <div class="stat-label">Leben</div>
            </div>

            <div id="weapon-indicator">
                <div class="weapon-slot active" id="slot-1" onclick="switchWeapon('rifle')">1: AK-47</div>
                <div class="weapon-slot" id="slot-2" onclick="switchWeapon('pistol')">2: DEAGLE</div>
                <div class="weapon-slot" id="slot-3" onclick="switchWeapon('sniper')">3: AWP</div>
            </div>

            <div class="hud-panel" id="ammo-panel">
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
                recoilForce: 0.08,
                reloadTime: 1600,
                automatic: true
            },
            pistol: {
                name: 'Desert Eagle',
                ammoMax: 7,
                reserveMax: 35,
                damage: 55,
                fireRate: 350,
                recoilForce: 0.16,
                reloadTime: 1100,
                automatic: false
            },
            sniper: {
                name: 'AWP Scharfschütze',
                ammoMax: 5,
                reserveMax: 15,
                damage: 100,
                fireRate: 1400,
                recoilForce: 0.45,
                reloadTime: 2300,
                automatic: false
            }
        };

        // --- WEB-AUDIO TON-GENERATOR ---
        var audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        function playSynthSound(type) {
            if (audioCtx.state === 'suspended') audioCtx.resume();
            var osc = audioCtx.createOscillator();
            var gain = audioCtx.createGain();
            var dest = audioCtx.destination;
            
            if (type === 'rifle') {
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(160, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(10, audioCtx.currentTime + 0.12);
                gain.gain.setValueAtTime(0.35, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.12);
                
                var filter = audioCtx.createBiquadFilter();
                filter.type = 'lowpass';
                filter.frequency.setValueAtTime(800, audioCtx.currentTime);
                
                osc.connect(filter); filter.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.12);
            } else if (type === 'pistol') {
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(90, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(8, audioCtx.currentTime + 0.22);
                gain.gain.setValueAtTime(0.45, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.22);
                osc.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.22);
            } else if (type === 'sniper') {
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(65, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(5, audioCtx.currentTime + 0.4);
                gain.gain.setValueAtTime(0.7, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.4);
                
                var lpf = audioCtx.createBiquadFilter();
                lpf.type = 'lowpass';
                lpf.frequency.setValueAtTime(500, audioCtx.currentTime);

                osc.connect(lpf); lpf.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.4);
            } else if (type === 'hit') {
                osc.type = 'triangle';
                osc.frequency.setValueAtTime(440, audioCtx.currentTime);
                osc.frequency.setValueAtTime(880, audioCtx.currentTime + 0.04);
                gain.gain.setValueAtTime(0.15, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.1);
                osc.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.1);
            } else if (type === 'reload') {
                osc.frequency.setValueAtTime(450, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(150, audioCtx.currentTime + 0.15);
                gain.gain.setValueAtTime(0.06, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.15);
                osc.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.15);
            } else if (type === 'jump') {
                osc.type = 'triangle';
                osc.frequency.setValueAtTime(130, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(280, audioCtx.currentTime + 0.12);
                gain.gain.setValueAtTime(0.12, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.12);
                osc.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.12);
            }
        }

        // --- GLOBALE VARIABLEN ---
        var scene, camera, renderer, controls;
        var ambientLight, directionalLight;
        var prevTime = performance.now();

        var fps = 0;
        var frameCount = 0;
        var fpsLastTime = performance.now();

        var myName = localStorage.getItem('standoff_alias') || "ProfiSpieler_" + Math.floor(Math.random()*900 + 100);
        var myId = localStorage.getItem('standoff_net_id') || "ID_" + Math.random().toString(36).substr(2, 9);
        var myCountry = localStorage.getItem('standoff_country') || "🇩🇪";
        localStorage.setItem('standoff_net_id', myId);

        var myKills = parseInt(localStorage.getItem('standoff_lifetime_kills')) || 0;

        var isDarkMode = localStorage.getItem('standoff_dark_mode') === 'true';

        var isDeployed = false;
        var localPlayerState = {
            id: myId,
            name: myName,
            country: myCountry,
            x: 0, y: 0, z: 0,
            yaw: 0,
            health: 100,
            kills: myKills,
            activeWeapon: 'rifle',
            shotCount: 0,
            damageEvents: [],
            resetHealth: false
        };

        var networkPlayers = {};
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

        var mouseXDelta = 0;
        var mouseYDelta = 0;
        var swayAmountX = 0;
        var swayAmountY = 0;
        var currentRecoilZ = 0;
        var currentRecoilRotX = 0;
        var bobbingTimer = 0;

        var fpvGunGroup;
        var tpvPlayerModel;
        var collidableBoxes = [];
        var particles = [];
        var bulletTraces = [];
        var dynamicMuzzleLight = null;

        // Restore form selections
        document.getElementById('username-input').value = myName;
        document.getElementById('country-input').value = myCountry;

        // Set initial theme buttons style
        toggleTheme(isDarkMode);

        document.getElementById('deploy-btn').addEventListener('click', function() {
            var inputVal = document.getElementById('username-input').value.trim();
            if (inputVal.length > 0) {
                myName = inputVal;
                localStorage.setItem('standoff_alias', myName);
            }
            myCountry = document.getElementById('country-input').value;
            localStorage.setItem('standoff_country', myCountry);

            localPlayerState.name = myName;
            localPlayerState.country = myCountry;

            isDeployed = true;
            controls.lock();

            spawnFarAway();
            networkSyncInterval = setInterval(syncWithServer, 80);
        });

        init();
        animate();

        function init() {
            camera = new THREE.PerspectiveCamera(72, window.innerWidth / window.innerHeight, 0.05, 1000);
            scene = new THREE.Scene();

            ambientLight = new THREE.AmbientLight(0xffffff, 1.4);
            scene.add(ambientLight);

            directionalLight = new THREE.DirectionalLight(0xfff5e6, 1.8);
            directionalLight.position.set(30, 60, 20);
            directionalLight.castShadow = true;
            directionalLight.shadow.mapSize.width = 1024;
            directionalLight.shadow.mapSize.height = 1024;
            directionalLight.shadow.bias = -0.0005;
            scene.add(directionalLight);

            // Apply selected Theme parameters to Three.js scene
            applyThreeTheme(isDarkMode);

            var blocker = document.getElementById('blocker');
            controls = new THREE.PointerLockControls(camera, document.body);

            controls.addEventListener('lock', function() {
                if (isDeployed) blocker.style.opacity = '0';
                setTimeout(function() { if (controls.isLocked) blocker.style.display = 'none'; }, 300);
            });
            controls.addEventListener('unlock', function() {
                blocker.style.display = 'flex';
                setTimeout(function() { blocker.style.opacity = '1'; }, 10);
            });

            scene.add(controls.getObject());

            document.addEventListener('mousemove', function(e) {
                if (controls.isLocked) {
                    mouseXDelta += e.movementX;
                    mouseYDelta += e.movementY;
                }
            });

            buildTacticalMap();
            buildFpvViewmodel();
            buildTpvPlayerModel();
            setupControls();

            renderer = new THREE.WebGLRenderer({ antialias: true, powerPreference: "high-performance" });
            renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
            renderer.setSize(window.innerWidth, window.innerHeight);
            renderer.shadowMap.enabled = true;
            renderer.shadowMap.type = THREE.PCFSoftShadowMap;
            renderer.toneMapping = THREE.ACESFilmicToneMapping;
            renderer.toneMappingExposure = 1.05;
            
            document.getElementById('game-container').appendChild(renderer.domElement);

            window.addEventListener('resize', onWindowResize);

            updateViewMode();
            updateHUD();
        }

        // Real-Time HTML and WebGL Theme Toggle Engine
        function toggleTheme(dark) {
            isDarkMode = dark;
            localStorage.setItem('standoff_dark_mode', dark ? 'true' : 'false');
            
            var body = document.body;
            var lightBtn = document.getElementById('theme-light-btn');
            var darkBtn = document.getElementById('theme-dark-btn');

            if (dark) {
                body.classList.add('dark-theme');
                darkBtn.classList.add('active');
                lightBtn.classList.remove('active');
            } else {
                body.classList.remove('dark-theme');
                lightBtn.classList.add('active');
                darkBtn.classList.remove('active');
            }

            if (scene) {
                applyThreeTheme(dark);
            }
        }

        function applyThreeTheme(dark) {
            if (dark) {
                scene.background = new THREE.Color('#0a0d14');
                scene.fog = new THREE.FogExp2('#0a0d14', 0.018);
                ambientLight.color.setHex(0x1e293b);
                ambientLight.intensity = 0.8;
                directionalLight.color.setHex(0xa5b4fc);
                directionalLight.intensity = 1.4;
            } else {
                scene.background = new THREE.Color('#e2e8f0');
                scene.fog = new THREE.FogExp2('#e2e8f0', 0.012);
                ambientLight.color.setHex(0xffffff);
                ambientLight.intensity = 1.4;
                directionalLight.color.setHex(0xfff5e6);
                directionalLight.intensity = 1.8;
            }
        }

        // --- MAP AUFBAU (160x160 Units - Komplett offen im Zentrum) ---
        function buildTacticalMap() {
            var canvas = document.createElement('canvas');
            canvas.width = 128;
            canvas.height = 128;
            var ctx = canvas.getContext('2d');
            ctx.fillStyle = '#f8fafc';
            ctx.fillRect(0, 0, 128, 128);
            ctx.strokeStyle = '#cbd5e1';
            ctx.lineWidth = 1;
            ctx.strokeRect(0, 0, 128, 128);
            ctx.strokeStyle = '#ff6a00';
            ctx.globalAlpha = 0.08;
            ctx.strokeRect(16, 16, 96, 96);
            
            var floorTex = new THREE.CanvasTexture(canvas);
            floorTex.wrapS = THREE.RepeatWrapping;
            floorTex.wrapT = THREE.RepeatWrapping;
            floorTex.repeat.set(80, 80);

            var groundGeo = new THREE.PlaneGeometry(160, 160);
            var groundMat = new THREE.MeshStandardMaterial({ 
                map: floorTex, 
                roughness: 0.5,
                metalness: 0.2
            });
            var ground = new THREE.Mesh(groundGeo, groundMat);
            ground.rotation.x = -Math.PI / 2;
            ground.receiveShadow = true;
            scene.add(ground);

            // Äußere Barrikaden am Map-Rand (Koordinaten -80 bis 80)
            createTechStructure(0, 5, -80, 160, 10, 2, '#cbd5e1', '#ff6a00');
            createTechStructure(0, 5, 80, 160, 10, 2, '#cbd5e1', '#ff6a00');
            createTechStructure(-80, 5, 0, 2, 10, 160, '#cbd5e1', '#ff6a00');
            createTechStructure(80, 5, 0, 2, 10, 160, '#cbd5e1', '#ff6a00');

            // Zentrum (0,0) bleibt vollkommen unverbaut für Treffpunkte.
            // Ringförmig platzierte Strukturen um das Zentrum herum:
            createTechStructure(-35, 4, -35, 12, 8, 12, '#94a3b8');
            createTechStructure(35, 4, -35, 12, 8, 12, '#94a3b8');
            createTechStructure(-35, 4, 35, 12, 8, 12, '#94a3b8');
            createTechStructure(35, 4, 35, 12, 8, 12, '#94a3b8');

            createTechStructure(-45, 5, 0, 4, 10, 16, '#cbd5e1', '#00e5ff');
            createTechStructure(45, 5, 0, 4, 10, 16, '#cbd5e1', '#00e5ff');

            // Kleinere taktische Deckungskisten am Rand des Zentrums
            createCrateMesh(-18, 1.5, -18, 3, 3, 3, '#64748b', true);
            createCrateMesh(18, 1.5, -18, 3, 3, 3, '#64748b', true);
            createCrateMesh(-18, 1.5, 18, 3, 3, 3, '#64748b', true);
            createCrateMesh(18, 1.5, 18, 3, 3, 3, '#64748b', true);
        }

        function createTechStructure(x, y, z, w, h, d, baseColor, stripeColor) {
            var group = new THREE.Group();
            var mainGeo = new THREE.BoxGeometry(w, h, d);
            var mainMat = new THREE.MeshStandardMaterial({ color: baseColor, roughness: 0.4, metalness: 0.1 });
            var mainMesh = new THREE.Mesh(mainGeo, mainMat);
            mainMesh.castShadow = true;
            mainMesh.receiveShadow = true;
            group.add(mainMesh);

            if (stripeColor) {
                var stripeHeight = 0.25;
                var stripeGeo = new THREE.BoxGeometry(w + 0.05, stripeHeight, d + 0.05);
                var stripeMat = new THREE.MeshBasicMaterial({ color: stripeColor });
                var stripe = new THREE.Mesh(stripeGeo, stripeMat);
                stripe.position.y = 1.5;
                group.add(stripe);
            }

            group.position.set(x, y, z);
            scene.add(group);
            collidableBoxes.push(new THREE.Box3().setFromObject(mainMesh));
        }

        function createCrateMesh(x, y, z, w, h, d, baseColor, highContrast) {
            var group = new THREE.Group();
            var geo = new THREE.BoxGeometry(w, h, d);
            var mat = new THREE.MeshStandardMaterial({ color: baseColor, roughness: 0.4, metalness: 0.2 });
            var mesh = new THREE.Mesh(geo, mat);
            mesh.castShadow = true;
            mesh.receiveShadow = true;
            group.add(mesh);

            if (highContrast) {
                var frameGeo = new THREE.BoxGeometry(w + 0.02, h + 0.02, d + 0.02);
                var frameMat = new THREE.MeshBasicMaterial({ color: '#ff6a00', wireframe: true });
                var frame = new THREE.Mesh(frameGeo, frameMat);
                group.add(frame);
            }

            group.position.set(x, y, z);
            scene.add(group);
            collidableBoxes.push(new THREE.Box3().setFromObject(mesh));
        }

        // --- SPIELERMODELLE (FPV & TPV) ---
        function buildFpvViewmodel() {
            fpvGunGroup = new THREE.Group();

            var rifleGroup = new THREE.Group();
            rifleGroup.name = "rifle";
            var rBody = new THREE.Mesh(new THREE.BoxGeometry(0.04, 0.06, 0.38), new THREE.MeshStandardMaterial({ color: 0x334155, roughness: 0.4 }));
            var rBarrel = new THREE.Mesh(new THREE.CylinderGeometry(0.009, 0.009, 0.32), new THREE.MeshStandardMaterial({ color: 0x0f172a, metalness: 0.8 }));
            rBarrel.rotation.x = Math.PI / 2;
            rBarrel.position.set(0, 0.01, -0.32);
            var rStock = new THREE.Mesh(new THREE.BoxGeometry(0.035, 0.07, 0.22), new THREE.MeshStandardMaterial({ color: 0x1e1b18 }));
            rStock.position.set(0, -0.015, 0.22);
            rifleGroup.add(rBody, rBarrel, rStock);

            var deagleGroup = new THREE.Group();
            deagleGroup.name = "pistol";
            deagleGroup.visible = false;
            var dSlide = new THREE.Mesh(new THREE.BoxGeometry(0.035, 0.05, 0.22), new THREE.MeshStandardMaterial({ color: 0x94a3b8, metalness: 0.9, roughness: 0.2 }));
            var dGrip = new THREE.Mesh(new THREE.BoxGeometry(0.03, 0.07, 0.045), new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.8 }));
            dGrip.position.set(0, -0.05, 0.04); 
            dGrip.rotation.x = -Math.PI / 12;
            deagleGroup.add(dSlide, dGrip);

            var sniperGroup = new THREE.Group();
            sniperGroup.name = "sniper";
            sniperGroup.visible = false;
            var sBody = new THREE.Mesh(new THREE.BoxGeometry(0.042, 0.07, 0.48), new THREE.MeshStandardMaterial({ color: 0x1e3a1e, roughness: 0.6 }));
            var sBarrel = new THREE.Mesh(new THREE.CylinderGeometry(0.01, 0.01, 0.58), new THREE.MeshStandardMaterial({ color: 0x0f172a, metalness: 0.9 }));
            sBarrel.rotation.x = Math.PI/2; 
            sBarrel.position.set(0, 0.01, -0.48);
            var sScope = new THREE.Mesh(new THREE.CylinderGeometry(0.014, 0.014, 0.16), new THREE.MeshStandardMaterial({ color: 0x111111, metalness: 0.6 }));
            sScope.rotation.x = Math.PI/2; 
            sScope.position.set(0, 0.05, -0.08);
            sniperGroup.add(sBody, sBarrel, sScope);

            fpvGunGroup.add(rifleGroup, deagleGroup, sniperGroup);
            fpvGunGroup.position.set(0.18, -0.15, -0.38);
            camera.add(fpvGunGroup);
        }

        function buildTpvPlayerModel() {
            tpvPlayerModel = new THREE.Group();

            var torso = new THREE.Mesh(new THREE.BoxGeometry(0.7, 1.1, 0.35), new THREE.MeshStandardMaterial({ color: 0x3b82f6, roughness: 0.4 }));
            torso.position.y = 0.55; 
            torso.castShadow = true; 
            tpvPlayerModel.add(torso);

            var head = new THREE.Mesh(new THREE.SphereGeometry(0.26, 12, 12), new THREE.MeshStandardMaterial({ color: 0xf1f5f9 }));
            head.position.y = 1.25; 
            tpvPlayerModel.add(head);

            var gunArm = new THREE.Mesh(new THREE.BoxGeometry(0.11, 0.11, 0.45), new THREE.MeshStandardMaterial({ color: 0x1e293b }));
            gunArm.position.set(0.4, 0.65, -0.18); 
            tpvPlayerModel.add(gunArm);

            tpvPlayerModel.visible = false;
            scene.add(tpvPlayerModel);
        }

        function createNetworkModelInstance() {
            var group = new THREE.Group();

            var torso = new THREE.Mesh(new THREE.BoxGeometry(0.7, 1.1, 0.35), new THREE.MeshStandardMaterial({ color: 0xef4444, roughness: 0.4 }));
            torso.position.y = 0.55; 
            torso.castShadow = true; 
            group.add(torso);

            var head = new THREE.Mesh(new THREE.SphereGeometry(0.26, 12, 12), new THREE.MeshStandardMaterial({ color: 0x1e293b }));
            head.position.y = 1.25; 
            group.add(head);

            var mask = new THREE.Mesh(new THREE.BoxGeometry(0.18, 0.08, 0.22), new THREE.MeshBasicMaterial({ color: 0xff6a00 }));
            mask.position.set(0, 1.25, -0.18); 
            group.add(mask);

            var gunArm = new THREE.Mesh(new THREE.BoxGeometry(0.11, 0.11, 0.45), new THREE.MeshStandardMaterial({ color: 0x111111 }));
            gunArm.position.set(0.4, 0.65, -0.18); 
            group.add(gunArm);

            scene.add(group);
            return group;
        }

        function spawnFarAway() {
            // Spawns closer to the empty meeting plaza inside boundary limit
            var testX = (Math.random() - 0.5) * 40;
            var testZ = (Math.random() - 0.5) * 40;
            player.position.set(testX, 0, testZ);
        }

        // --- STEUERUNG ---
        function setupControls() {
            var onKeyDown = function(e) {
                if (!isDeployed) return;
                switch (e.code) {
                    case 'KeyW': moveForward = true; break;
                    case 'KeyS': moveBackward = true; break;
                    case 'KeyA': moveLeft = true; break;
                    case 'KeyD': moveRight = true; break;
                    case 'ShiftLeft':
                    case 'ShiftRight': 
                        isSprinting = true; 
                        document.getElementById('crosshair').classList.add('sprinting');
                        break;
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
                    case 'ShiftRight': 
                        isSprinting = false; 
                        document.getElementById('crosshair').classList.remove('sprinting');
                        break;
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

        // --- SCHIESS-SYSTEM ---
        function shoot() {
            var currentWeapon = weaponState[currentWeaponType];
            var config = WEAPONS_DATA[currentWeaponType];

            if (currentWeapon.ammo <= 0) {
                reload();
                return;
            }

            currentWeapon.ammo--;
            updateHUD();

            currentRecoilZ += config.recoilForce * 0.8;
            currentRecoilRotX += config.recoilForce * 1.8;

            if (!isThirdPerson && !isScoped) {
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
                var oppHitTarget = new THREE.Mesh(new THREE.CylinderGeometry(0.55, 0.55, 2.1, 8));
                oppHitTarget.position.copy(opp.mesh.position);
                oppHitTarget.position.y += 1.05;
                oppHitTarget.updateMatrixWorld();
                oppHitTarget.isPlayerHit = true;
                oppHitTarget.playerIdRef = id;
                targetPool.push(oppHitTarget);
            }

            var intersects = raycaster.intersectObjects(targetPool, true);
            var originPoint = isThirdPerson ? tpvPlayerModel.position.clone().add(new THREE.Vector3(0.4, 1.1, -0.18)) : fpvGunGroup.getWorldPosition(new THREE.Vector3());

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

                    var hitmarker = document.getElementById('hitmarker');
                    hitmarker.classList.add('active');
                    setTimeout(function() { hitmarker.classList.remove('active'); }, 120);

                    if (targetPrevHealth > 0 && (targetPrevHealth - damageDealt) <= 0) {
                        localPlayerState.kills++;
                        localStorage.setItem('standoff_lifetime_kills', localPlayerState.kills);
                        displayRoundBanner("ELIMINIERT: " + networkPlayers[targetId].data.name.toUpperCase());
                    }
                    
                    playSynthSound('hit');
                    createHitParticles(hit.point, 0xef4444, 14);
                } else {
                    createHitParticles(hit.point, 0xff6a00, 6);
                }
            } else {
                var targetPoint = new THREE.Vector3();
                raycaster.ray.at(100, targetPoint);
                createBulletTrace(originPoint, targetPoint);
            }
        }

        function createMuzzleFlash() {
            var flashGeo = new THREE.SphereGeometry(0.055, 6, 6);
            var flashMat = new THREE.MeshBasicMaterial({ color: 0xffaa00, transparent: true, opacity: 0.9 });
            var flash = new THREE.Mesh(flashGeo, flashMat);
            
            if (currentWeaponType === 'rifle') flash.position.set(0.18, -0.14, -0.7);
            if (currentWeaponType === 'pistol') flash.position.set(0.18, -0.15, -0.6);
            if (currentWeaponType === 'sniper') flash.position.set(0.18, -0.13, -0.86);
            
            camera.add(flash);

            if (!dynamicMuzzleLight) {
                dynamicMuzzleLight = new THREE.PointLight(0xffa500, 6.0, 15);
                scene.add(dynamicMuzzleLight);
            }
            var worldBarrelPos = new THREE.Vector3();
            flash.getWorldPosition(worldBarrelPos);
            dynamicMuzzleLight.position.copy(worldBarrelPos);
            dynamicMuzzleLight.intensity = 8.0;

            setTimeout(function() { 
                camera.remove(flash); 
                if (dynamicMuzzleLight) dynamicMuzzleLight.intensity = 0;
            }, 55);
        }

        function createBulletTrace(from, to) {
            var geo = new THREE.BufferGeometry().setFromPoints([from, to]);
            var mat = new THREE.LineBasicMaterial({ color: 0xfff3d1, transparent: true, opacity: 0.8 });
            var line = new THREE.Line(geo, mat);
            scene.add(line);
            bulletTraces.push({ line: line, age: 0, maxAge: 0.06 });
        }

        function createHitParticles(pos, color, count) {
            for (var i = 0; i < count; i++) {
                var pGeo = new THREE.BoxGeometry(0.07, 0.07, 0.07);
                var pMat = new THREE.MeshBasicMaterial({ color: color });
                var p = new THREE.Mesh(pGeo, pMat);
                p.position.copy(pos);
                scene.add(p);
                particles.push({
                    mesh: p,
                    velocity: new THREE.Vector3((Math.random() - 0.5) * 6, Math.random() * 5 + 1.5, (Math.random() - 0.5) * 6),
                    age: 0,
                    maxAge: 0.35 + Math.random() * 0.25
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

        function registerLocalDeath() {
            isDeployed = false;
            controls.unlock();

            var blocker = document.getElementById('blocker');
            var instructions = document.getElementById('instructions');
            blocker.style.display = 'flex';
            blocker.style.opacity = '1';

            instructions.innerHTML = `
                <h1 style="color:#ef4444; text-shadow:0 0 15px rgba(239, 68, 68, 0.2)">ELIMINIERT</h1>
                <p style="color:var(--text-body); margin-bottom: 25px;">Wiedereinstieg läuft...</p>
                <button id="redeploy-btn" style="background:#ef4444; color:#fff; padding:14px 32px; font-weight:800; border:none; border-radius:8px; font-size:1.1em; cursor:pointer; width:100%; transition: all 0.2s var(--ease-out-expo);">ERNEUT EINSTEIGEN</button>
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

            var hpPanel = document.getElementById('health-panel');
            hpPanel.style.transform = 'scale(1.15)';
            setTimeout(function() { hpPanel.style.transform = 'scale(1.0)'; }, 100);

            var flash = document.getElementById('damage-flash');
            flash.style.opacity = '1';
            setTimeout(function() { flash.style.opacity = '0'; }, 200);

            if (player.health <= 0) {
                registerLocalDeath();
            }
        }

        // --- KOLLISIONSPRÜFUNG ---
        function checkCollision(pos) {
            var pRadius = 0.52;
            var playerBox = new THREE.Box3(
                new THREE.Vector3(pos.x - pRadius, 0, pos.z - pRadius),
                new THREE.Vector3(pos.x + pRadius, 3.2, pos.z + pRadius)
            );

            // Bounds are unified precisely up to outer boundaries of 160x160 map bounds
            if (pos.x < -79 || pos.x > 79 || pos.z < -79 || pos.z > 79) return true;

            for (var i = 0; i < collidableBoxes.length; i++) {
                if (playerBox.intersectsBox(collidableBoxes[i])) {
                    return true;
                }
            }
            return false;
        }

        // --- HTTP STATE-BROKER SYNCHRONISIERUNG ---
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
                console.error("LAN Verbindung abgebrochen: ", err);
            });
        }

        function processServerDatabase(db) {
            var leaderboardHtml = '';
            var activeIds = {};

            var sortedList = Object.keys(db).map(function(k) { return db[k]; });
            sortedList.sort(function(a, b) { return (b.kills || 0) - (a.kills || 0); });

            sortedList.forEach(function(pData) {
                var isMe = pData.id === myId;
                var countryTag = pData.country || "";
                leaderboardHtml += `
                    <div class="leaderboard-row" style="${isMe ? 'color: var(--brand-primary); font-weight:800;' : ''}">
                        <span style="max-width:110px; overflow:hidden; text-overflow:ellipsis;">${countryTag} ${pData.name}</span>
                        <span>${pData.kills || 0} K</span>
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
                    label.innerText = (netData.country ? netData.country + " " : "") + netData.name;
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
                    op.labelEl.innerText = (netData.country ? netData.country + " " : "") + netData.name;

                    if (netData.shotCount > op.localShotCount) {
                        var opponentBarrel = op.mesh.position.clone().add(new THREE.Vector3(0.4, 0.65, -0.18));
                        var directionVector = new THREE.Vector3(Math.sin(netData.yaw), 0, Math.cos(netData.yaw));
                        var lineEnd = opponentBarrel.clone().addScaledVector(directionVector, 40);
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

        // --- FRAME PHYSICS & GRAPHICS UPDATE ---
        function animate() {
            requestAnimationFrame(animate);

            var time = performance.now();
            var delta = (time - prevTime) / 1000;
            prevTime = time;

            frameCount++;
            if (time >= fpsLastTime + 1000) {
                fps = Math.round((frameCount * 1000) / (time - fpsLastTime));
                document.getElementById('fps-counter').innerText = fps + " FPS";
                frameCount = 0;
                fpsLastTime = time;
            }

            if (isDeployed) {
                player.velocity.x -= player.velocity.x * 9.0 * delta;
                player.velocity.z -= player.velocity.z * 9.0 * delta;
                player.velocity.y -= 9.8 * 3.4 * delta;

                var cameraDir = new THREE.Vector3();
                camera.getWorldDirection(cameraDir);
                cameraDir.y = 0; 
                cameraDir.normalize();

                var cameraRight = new THREE.Vector3();
                cameraRight.crossVectors(camera.up, cameraDir).normalize();

                var moveVec = new THREE.Vector3(0, 0, 0);

                if (controls.isLocked) {
                    if (moveForward) moveVec.add(cameraDir);
                    if (moveBackward) moveVec.sub(cameraDir);
                    if (moveLeft) moveVec.add(cameraRight);
                    if (moveRight) moveVec.sub(cameraRight);
                    moveVec.normalize();

                    var isCurrentlyMoving = moveForward || moveBackward || moveLeft || moveRight;

                    var currentSpeed = 5.2;
                    if (isSprinting && moveForward) {
                        currentSpeed = 9.2;
                        if (!isScoped) camera.fov += (80 - camera.fov) * 0.1;
                        if (isCurrentlyMoving) bobbingTimer += delta * 15;
                    } else {
                        if (!isScoped) camera.fov += (72 - camera.fov) * 0.1;
                        if (isCurrentlyMoving) bobbingTimer += delta * 9;
                    }

                    if (isScoped) {
                        camera.fov += (18 - camera.fov) * 0.15;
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

                    swayAmountX += (mouseXDelta * -0.0006 - swayAmountX) * 0.15;
                    swayAmountY += (mouseYDelta * -0.0006 - swayAmountY) * 0.15;
                    mouseXDelta = 0;
                    mouseYDelta = 0;

                    currentRecoilZ += (0 - currentRecoilZ) * 0.1;
                    currentRecoilRotX += (0 - currentRecoilRotX) * 0.1;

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
                        camera.position.y += 1.55;

                        if (isCurrentlyMoving && player.isGrounded) {
                            var bobFactor = isSprinting ? 0.07 : 0.045;
                            camera.position.y += Math.sin(bobbingTimer) * (bobFactor * 0.5);
                            camera.position.x += Math.cos(bobbingTimer * 0.5) * (bobFactor * 0.4);
                        }

                        if (!isScoped) {
                            fpvGunGroup.position.x = 0.18 + swayAmountX;
                            fpvGunGroup.position.y = -0.15 + swayAmountY;
                            fpvGunGroup.position.z = -0.38 + currentRecoilZ;
                            
                            fpvGunGroup.rotation.y = swayAmountX * 1.5;
                            fpvGunGroup.rotation.x = -currentRecoilRotX + (swayAmountY * 1.5);
                        }
                    }
                } else {
                    camera.position.copy(player.position);
                    camera.position.y += 1.55;
                }
            } else {
                camera.position.copy(player.position);
                camera.position.y += 1.55;
            }

            for (var id in networkPlayers) {
                var op = networkPlayers[id];
                op.mesh.position.lerp(op.targetPos, 0.22);
                op.mesh.rotation.y = THREE.MathUtils.lerp(op.mesh.rotation.y, op.targetYaw + Math.PI, 0.22);

                var screenPos = op.mesh.position.clone();
                screenPos.y += 2.0;
                screenPos.project(camera);

                if (screenPos.z > 1) {
                    op.labelEl.style.opacity = '0';
                } else {
                    op.labelEl.style.opacity = '1';
                    var screenX = (screenPos.x *  .5 + .5) * window.innerWidth;
                    var screenY = (screenPos.y * -.5 + .5) * window.innerHeight;
                    op.labelEl.style.left = screenX + 'px';
                    op.labelEl.style.top = screenY + 'px';
                }
            }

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