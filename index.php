<?php
// ============================================================================
// EIGNER PHP-STATE-BROKER (DATENBANK-ERSATZ FÜR LOKALES NETZWERK)
// ============================================================================
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    $stateFile = __DIR__ . '/game_state.json';
    $maxPlayers = 16;
    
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

                // Hard cap: only 16 active players can be in the game at the same time.
                // Existing active players may keep syncing; new players are ignored until a slot opens.
                if (!isset($data[$playerId]) && count($data) >= $maxPlayers) {
                    ftruncate($fp, 0);
                    rewind($fp);
                    fwrite($fp, json_encode($data, JSON_UNESCAPED_SLASHES));
                    fflush($fp);
                    flock($fp, LOCK_UN);
                    fclose($fp);
                    echo json_encode($data);
                    exit;
                }

                $input['lastSeen'] = $now;
                
                if (isset($input['damageEvents']) && is_array($input['damageEvents'])) {
                    foreach ($input['damageEvents'] as $evt) {
                        $targetId = $evt['targetId'];
                        $dmg = $evt['damage'];
                        
                        // Apply damage only if the target player is not in hiding state
                        if (isset($data[$targetId])) {
                            $isTargetHiding = $data[$targetId]['isHiding'] ?? false;
                            if (!$isTargetHiding) {
                                $data[$targetId]['health'] = max(0, ($data[$targetId]['health'] ?? 100) - $dmg);
                            }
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
    <title>Fortnite Standoff 3D Arena</title>
    <style>
        :root {
            --brand-primary: #8b5cf6;
            --brand-primary-glow: rgba(139, 92, 246, 0.35);
            --brand-accent: #00e5ff;
            --ease-out-expo: cubic-bezier(0.16, 1, 0.3, 1);
            
            --bg-body: #0b0f19;
            --text-body: #f1f5f9;
            --bg-glass: rgba(15, 23, 42, 0.8);
            --border-glass: rgba(255, 255, 255, 0.1);
            --box-shadow: 0 12px 40px rgba(0, 0, 0, 0.5);
        }

        body.light-theme {
            --bg-body: #f1f5f9;
            --text-body: #0f172a;
            --bg-glass: rgba(255, 255, 255, 0.85);
            --border-glass: rgba(15, 23, 42, 0.08);
            --box-shadow: 0 10px 30px rgba(15, 23, 42, 0.15);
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

        #game-container canvas {
            display: block;
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            z-index: 1;
        }

        #vignette-overlay {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            background: radial-gradient(circle, transparent 40%, rgba(15, 23, 42, 0.45) 100%);
            pointer-events: none;
            z-index: 2;
        }

        #crosshair-container {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            pointer-events: none;
            z-index: 10;
        }

        #crosshair {
            width: 24px;
            height: 24px;
            position: relative;
            transition: transform 0.1s var(--ease-out-expo);
        }

        #crosshair.aiming {
            transform: scale(0.6);
        }

        #crosshair.sprinting {
            transform: scale(1.8);
        }

        .crosshair-line {
            position: absolute;
            background: var(--brand-accent);
            box-shadow: 0 0 4px var(--brand-accent);
            border-radius: 1px;
        }

        .ch-top { top: -8px; left: 11px; width: 2px; height: 8px; }
        .ch-bottom { bottom: -8px; left: 11px; width: 2px; height: 8px; }
        .ch-left { left: -8px; top: 11px; width: 8px; height: 2px; }
        .ch-right { right: -8px; top: 11px; width: 8px; height: 2px; }
        .ch-dot { top: 11px; left: 11px; width: 2px; height: 2px; background: #fff; }

        #hitmarker {
            position: absolute;
            top: 50%;
            left: 50%;
            width: 32px;
            height: 32px;
            transform: translate(-50%, -50%) rotate(45deg);
            pointer-events: none;
            opacity: 0;
            transition: opacity 0.08s ease-out, transform 0.08s var(--ease-out-expo);
        }

        #hitmarker.active {
            opacity: 1;
            transform: translate(-50%, -50%) rotate(45deg) scale(1.25);
        }

        .hm-line {
            position: absolute;
            background: #ef4444;
            box-shadow: 0 0 6px rgba(239, 68, 68, 0.8);
        }
        .hm-1 { top: 0; left: 15px; width: 2px; height: 10px; }
        .hm-2 { bottom: 0; left: 15px; width: 2px; height: 10px; }
        .hm-3 { left: 0; top: 15px; width: 10px; height: 2px; }
        .hm-4 { right: 0; top: 15px; width: 10px; height: 2px; }

        #scope-overlay {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            pointer-events: none;
            z-index: 8;
            display: none;
            background: radial-gradient(circle at center, transparent 28%, #030712 68%);
            backdrop-filter: blur(3px);
        }
        .scope-line-h {
            position: absolute;
            top: 50%; left: 0; width: 100%; height: 2px;
            background: rgba(239, 68, 68, 0.6);
        }
        .scope-line-v {
            position: absolute;
            left: 50%; top: 0; width: 2px; height: 100%;
            background: rgba(239, 68, 68, 0.6);
        }
        .scope-lens-reflection {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            background: radial-gradient(circle at 75% 25%, rgba(0, 229, 255, 0.15) 0%, transparent 55%);
        }

        .player-label {
            position: absolute;
            color: #ffffff;
            background: rgba(13, 18, 30, 0.85);
            border: 1px solid var(--brand-primary);
            backdrop-filter: blur(6px);
            padding: 4px 10px;
            border-radius: 8px;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 0.05em;
            transform: translate(-50%, -100%);
            pointer-events: none;
            z-index: 9;
            white-space: nowrap;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.4);
            transition: opacity 0.15s ease;
        }

        #blocker {
            position: absolute;
            width: 100%;
            height: 100%;
            background-color: var(--bg-body);
            backdrop-filter: blur(20px);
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
            border-radius: 24px;
            border: 1px solid var(--border-glass);
            box-shadow: var(--box-shadow);
            max-width: 540px;
            width: 85%;
        }

        h1 {
            font-size: 2.1em;
            font-weight: 900;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            margin-bottom: 20px;
            background: linear-gradient(135deg, #a78bfa 0%, #06b6d4 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            text-shadow: 0 4px 12px rgba(139, 92, 246, 0.2);
        }

        .lobby-row {
            display: flex;
            gap: 12px;
            margin-bottom: 20px;
        }

        input[type="text"], select {
            background: rgba(15, 23, 42, 0.3);
            border: 1px solid var(--border-glass);
            color: #fff;
            padding: 14px 18px;
            font-size: 1.05em;
            border-radius: 12px;
            outline: none;
            transition: all 0.2s var(--ease-out-expo);
            box-sizing: border-box;
        }

        body.light-theme input[type="text"], body.light-theme select {
            color: #0f172a;
            background: rgba(255, 255, 255, 0.8);
        }

        input[type="text"]:focus, select:focus {
            border-color: var(--brand-primary);
            box-shadow: 0 0 15px var(--brand-primary-glow);
        }

        #username-input { flex: 2; }
        #country-input { flex: 1; }

        .theme-selector {
            display: flex;
            background: rgba(15, 23, 42, 0.4);
            border-radius: 12px;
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
            font-weight: 800;
            font-size: 0.85em;
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.25s var(--ease-out-expo);
        }

        .theme-btn.active {
            background: var(--brand-primary);
            color: #ffffff;
            box-shadow: 0 4px 12px var(--brand-primary-glow);
        }

        .controls-list {
            text-align: left;
            margin: 20px auto;
            max-width: 460px;
            line-height: 1.8;
            font-size: 0.82em;
            color: var(--text-body);
            opacity: 0.9;
            border-top: 1px solid var(--border-glass);
            padding-top: 15px;
        }

        .key {
            background: rgba(255, 255, 255, 0.15);
            color: #fff;
            padding: 2px 6px;
            border-radius: 6px;
            font-weight: 800;
            font-family: monospace;
            border-bottom: 2px solid rgba(0, 0, 0, 0.3);
        }
        body.light-theme .key {
            background: rgba(15, 23, 42, 0.08);
            color: #0f172a;
        }

        #deploy-btn {
            background: linear-gradient(135deg, #8b5cf6 0%, #6d28d9 100%);
            color: #ffffff;
            border: none;
            padding: 16px 32px;
            font-size: 1.15em;
            font-weight: 900;
            letter-spacing: 0.08em;
            border-radius: 12px;
            cursor: pointer;
            width: 100%;
            transition: all 0.2s var(--ease-out-expo);
            box-shadow: 0 4px 15px var(--brand-primary-glow);
        }

        #deploy-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px var(--brand-primary-glow);
        }

        #round-banner {
            position: absolute;
            top: 25%;
            left: 50%;
            transform: translate(-50%, -50%);
            z-index: 15;
            color: #fff;
            font-size: 2.2em;
            font-weight: 950;
            text-align: center;
            text-transform: uppercase;
            text-shadow: 0 0 15px rgba(139, 92, 246, 0.9);
            letter-spacing: 0.15em;
            pointer-events: none;
            display: none;
            animation: bannerPulse 0.3s var(--ease-out-expo) forwards;
        }

        #stealth-badge {
            position: absolute;
            top: 100px;
            left: 50%;
            transform: translateX(-50%);
            background: rgba(6, 182, 212, 0.9);
            border: 1px solid rgba(255, 255, 255, 0.3);
            color: #ffffff;
            padding: 8px 20px;
            border-radius: 20px;
            font-weight: 900;
            font-size: 0.9em;
            letter-spacing: 0.12em;
            box-shadow: 0 0 15px rgba(6, 182, 212, 0.5);
            display: none;
            z-index: 10;
            pointer-events: none;
        }

        #leaderboard {
            position: absolute;
            top: 24px;
            left: 24px;
            background: var(--bg-glass);
            border: 1px solid var(--border-glass);
            backdrop-filter: blur(12px);
            border-radius: 16px;
            padding: 16px 20px;
            color: var(--text-body);
            z-index: 10;
            width: 230px;
            box-shadow: var(--box-shadow);
        }

        .leaderboard-title {
            font-size: 0.78em;
            color: var(--brand-accent);
            text-transform: uppercase;
            font-weight: 900;
            letter-spacing: 0.1em;
            margin-bottom: 12px;
            border-bottom: 1px solid var(--border-glass);
            padding-bottom: 8px;
        }

        .leaderboard-row {
            display: flex;
            justify-content: space-between;
            font-size: 0.85em;
            margin-bottom: 8px;
            color: var(--text-body);
        }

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
        }

        .hud-panel {
            background: var(--bg-glass);
            border: 1px solid var(--border-glass);
            backdrop-filter: blur(12px);
            padding: 16px 28px;
            border-radius: 16px;
            box-shadow: var(--box-shadow);
        }

        .stat-value {
            font-size: 2.6em;
            font-weight: 900;
            color: #fff;
            letter-spacing: -0.03em;
            text-shadow: 0 2px 10px rgba(0, 229, 255, 0.2);
        }
        body.light-theme .stat-value {
            color: #0f172a;
        }

        .stat-label {
            font-size: 0.75em;
            text-transform: uppercase;
            color: var(--text-body);
            opacity: 0.8;
            letter-spacing: 0.1em;
            margin-top: 4px;
            font-weight: 800;
        }

        #view-indicator {
            position: absolute;
            top: 24px;
            right: 150px;
            background: var(--bg-glass);
            border: 1px solid var(--border-glass);
            backdrop-filter: blur(12px);
            color: var(--text-body);
            padding: 8px 16px;
            border-radius: 10px;
            font-size: 0.75em;
            font-weight: 800;
            letter-spacing: 0.08em;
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
            border-radius: 10px;
            padding: 8px 16px;
            color: #10b981;
            font-family: monospace;
            font-size: 0.85em;
            font-weight: 800;
            pointer-events: none;
            z-index: 10;
        }

        #weapon-indicator {
            position: absolute;
            bottom: 24px;
            left: 50%;
            transform: translateX(-50%);
            display: flex;
            gap: 10px;
            pointer-events: auto;
        }

        .weapon-slot {
            background: var(--bg-glass);
            border: 1px solid var(--border-glass);
            backdrop-filter: blur(12px);
            color: var(--text-body);
            opacity: 0.7;
            padding: 12px 20px;
            border-radius: 12px;
            font-weight: 900;
            font-size: 0.8em;
            letter-spacing: 0.08em;
            transition: all 0.2s var(--ease-out-expo);
            box-shadow: 0 4px 15px rgba(0,0,0,0.2);
            cursor: pointer;
        }

        .weapon-slot.active {
            border-color: var(--brand-accent);
            color: var(--brand-accent);
            opacity: 1;
            box-shadow: 0 0 15px var(--brand-primary-glow);
            transform: translateY(-6px);
        }

        #damage-flash {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            background: radial-gradient(circle, transparent 20%, rgba(239, 68, 68, 0.45) 100%);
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
            color: var(--brand-accent);
            font-weight: 900;
            font-size: 1.3em;
            letter-spacing: 0.18em;
            text-shadow: 0 0 10px rgba(0, 229, 255, 0.6);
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
        <div id="round-banner">STURM SCHRUMPFT!</div>
        <div id="stealth-badge">TARNUNG AKTIV</div>

        <div id="scope-overlay">
            <div class="scope-line-h"></div>
            <div class="scope-line-v"></div>
            <div class="scope-lens-reflection"></div>
        </div>

        <div id="blocker">
            <div id="instructions">
                <h1>FORTNITE BATTLE STANDOFF</h1>
                
                <div class="theme-selector">
                    <button class="theme-btn active" id="theme-dark-btn" onclick="toggleTheme(true)">DARK MODE</button>
                    <button class="theme-btn" id="theme-light-btn" onclick="toggleTheme(false)">LIGHT MODE</button>
                </div>

                <div class="lobby-row">
                    <input type="text" id="username-input" placeholder="Spielername" maxlength="15" />
                    
                    <select id="country-input">
                        <option value="🇩🇪">🇩🇪 DE</option>
                        <option value="🇦🇹">🇦🇹 AT</option>
                        <option value="🇨🇭">🇨🇭 CH</option>
                        <option value="🇺🇸">🇺🇸 US</option>
                    </select>
                </div>

                <button id="deploy-btn">BATTLE BUS VERLASSEN</button>
                <div class="controls-list">
                    <div><span class="key">WASD</span> / <span class="key">Pfeile</span> &nbsp; Bewegen</div>
                    <div><span class="key">Maus</span> &nbsp; Sicht bewegen / Umsehen</div>
                    <div><span class="key">Umschalt</span> &nbsp; Rennen / Sprinten</div>
                    <div><span class="key">Leertaste</span> &nbsp; Springen</div>
                    <div><span class="key">C</span> / <span class="key">Strg</span> &nbsp; Hinsetzen / Aufstehen</div>
                    <div><span class="key">V</span> &nbsp; Sicht wechseln (1. / 3. Person)</div>
                    <div><span class="key">Linksklick</span> &nbsp; Feuern &nbsp;|&nbsp; <span class="key">Rechtsklick</span> &nbsp; Visier / Scope (Snipe Mode)</div>
                    <div><span class="key">1</span> , <span class="key">2</span> , <span class="key">3</span> , <span class="key">4</span> &nbsp; Waffenauswahl</div>
                </div>
            </div>
        </div>

        <div id="leaderboard">
            <div class="leaderboard-title">Kills Bestenliste</div>
            <div id="leaderboard-list"></div>
        </div>

        <div id="view-indicator">EGO-PERSPEKTIVE</div>
        <div id="fps-counter">-- FPS</div>

        <div id="hud">
            <div class="hud-panel" id="health-panel">
                <div class="stat-value" id="health-val">100</div>
                <div class="stat-label">Kondition</div>
            </div>

            <div id="weapon-indicator">
                <div class="weapon-slot active" id="slot-1" onclick="switchWeapon('rifle')">1: SCAR</div>
                <div class="weapon-slot" id="slot-2" onclick="switchWeapon('shotgun')">2: PUMP</div>
                <div class="weapon-slot" id="slot-3" onclick="switchWeapon('pistol')">3: PISTOLE</div>
                <div class="weapon-slot" id="slot-4" onclick="switchWeapon('sniper')">4: AWP</div>
            </div>

            <div class="hud-panel" id="ammo-panel">
                <div class="stat-value" id="ammo-val">30/120</div>
                <div class="stat-label">Munition</div>
            </div>
        </div>
    </div>

    <script>
        // --- DATA DESCRIPTIONS FOR WEAPONS (Now featuring 4 Weapons) ---
        var WEAPONS_DATA = {
            rifle: {
                name: 'Assault Rifle SCAR',
                ammoMax: 30,
                reserveMax: 120,
                damage: 33,
                fireRate: 120,
                recoilForce: 0.05,
                reloadTime: 1400,
                automatic: true,
                hasScope: false
            },
            shotgun: {
                name: 'Pump Action Shotgun',
                ammoMax: 5,
                reserveMax: 15,
                damage: 85,
                fireRate: 850,
                recoilForce: 0.28,
                reloadTime: 2000,
                automatic: false,
                hasScope: false
            },
            pistol: {
                name: 'Hand Cannon',
                ammoMax: 7,
                reserveMax: 35,
                damage: 50,
                fireRate: 350,
                recoilForce: 0.12,
                reloadTime: 900,
                automatic: false,
                hasScope: false
            },
            sniper: {
                name: 'Bolt-Action Sniper',
                ammoMax: 5,
                reserveMax: 10,
                damage: 100,
                fireRate: 1400,
                recoilForce: 0.45,
                reloadTime: 2300,
                automatic: false,
                hasScope: true
            }
        };

        // --- WEB-AUDIO SYNTHESIS SYSTEM ---
        var audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        function playSynthSound(type) {
            if (audioCtx.state === 'suspended') audioCtx.resume();
            var osc = audioCtx.createOscillator();
            var gain = audioCtx.createGain();
            var dest = audioCtx.destination;
            
            if (type === 'rifle') {
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(180, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(15, audioCtx.currentTime + 0.1);
                gain.gain.setValueAtTime(0.25, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.1);
                var filter = audioCtx.createBiquadFilter();
                filter.type = 'lowpass';
                filter.frequency.setValueAtTime(900, audioCtx.currentTime);
                osc.connect(filter); filter.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.1);
            } else if (type === 'shotgun') {
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(80, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(10, audioCtx.currentTime + 0.25);
                gain.gain.setValueAtTime(0.55, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.25);
                var filter = audioCtx.createBiquadFilter();
                filter.type = 'bandpass';
                filter.frequency.setValueAtTime(120, audioCtx.currentTime);
                osc.connect(filter); filter.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.25);
            } else if (type === 'pistol') {
                osc.type = 'triangle';
                osc.frequency.setValueAtTime(120, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(12, audioCtx.currentTime + 0.15);
                gain.gain.setValueAtTime(0.4, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.15);
                osc.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.15);
            } else if (type === 'sniper') {
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(65, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(5, audioCtx.currentTime + 0.45);
                gain.gain.setValueAtTime(0.7, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.45);
                var lpf = audioCtx.createBiquadFilter();
                lpf.type = 'lowpass';
                lpf.frequency.setValueAtTime(400, audioCtx.currentTime);
                osc.connect(lpf); lpf.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.45);
            } else if (type === 'hit') {
                osc.type = 'sine';
                osc.frequency.setValueAtTime(500, audioCtx.currentTime);
                osc.frequency.setValueAtTime(800, audioCtx.currentTime + 0.04);
                gain.gain.setValueAtTime(0.18, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.1);
                osc.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.1);
            } else if (type === 'reload') {
                osc.type = 'triangle';
                osc.frequency.setValueAtTime(250, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(500, audioCtx.currentTime + 0.12);
                gain.gain.setValueAtTime(0.08, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.12);
                osc.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.12);
            } else if (type === 'jump') {
                osc.type = 'sine';
                osc.frequency.setValueAtTime(140, audioCtx.currentTime);
                osc.frequency.exponentialRampToValueAtTime(300, audioCtx.currentTime + 0.12);
                gain.gain.setValueAtTime(0.1, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.12);
                osc.connect(gain); gain.connect(dest);
                osc.start(); osc.stop(audioCtx.currentTime + 0.12);
            }
        }

        // --- GLOBAL VARIABLES & STATE ---
        var scene, camera, renderer, controls;
        var ambientLight, directionalLight;
        var prevTime = performance.now();

        var fps = 0, frameCount = 0, fpsLastTime = performance.now();

        var myName = localStorage.getItem('standoff_alias') || "Player_" + Math.floor(Math.random()*900 + 100);
        var myId = localStorage.getItem('standoff_net_id') || "ID_" + Math.random().toString(36).substr(2, 9);
        var myCountry = localStorage.getItem('standoff_country') || "🇩🇪";
        localStorage.setItem('standoff_net_id', myId);

        var myKills = parseInt(localStorage.getItem('standoff_lifetime_kills')) || 0;
        var isDarkMode = (localStorage.getItem('standoff_dark_mode') !== 'false');

        var isDeployed = false;
        var localPlayerState = {
            id: myId, name: myName, country: myCountry,
            x: 0, y: 0, z: 0, yaw: 0,
            health: 100, kills: myKills,
            activeWeapon: 'rifle', shotCount: 0,
            damageEvents: [], resetHealth: false,
            isHiding: false,
            isSitting: false
        };

        var networkPlayers = {};
        var networkSyncInterval;

        var player = {
            position: new THREE.Vector3(0, 0, 0),
            velocity: new THREE.Vector3(),
            health: 100,
            isGrounded: true,
            radius: 0.6,
            standHeight: 1.6,
            sitHeight: 0.95,
            height: 1.6,
            isHiding: false,
            isSitting: false
        };

        var moveForward = false, moveBackward = false, moveLeft = false, moveRight = false;
        var isSprinting = false, isSitting = false, isThirdPerson = false, isAiming = false, isScoped = false;

        var currentWeaponType = 'rifle';
        var weaponState = {
            rifle: { ammo: WEAPONS_DATA.rifle.ammoMax, reserve: WEAPONS_DATA.rifle.reserveMax },
            shotgun: { ammo: WEAPONS_DATA.shotgun.ammoMax, reserve: WEAPONS_DATA.shotgun.reserveMax },
            pistol: { ammo: WEAPONS_DATA.pistol.ammoMax, reserve: WEAPONS_DATA.pistol.reserveMax },
            sniper: { ammo: WEAPONS_DATA.sniper.ammoMax, reserve: WEAPONS_DATA.sniper.reserveMax }
        };
        var isReloading = false, lastTimeFired = 0, isMouseDown = false;

        var mouseXDelta = 0, mouseYDelta = 0;
        var swayAmountX = 0, swayAmountY = 0;
        var currentRecoilZ = 0, currentRecoilRotX = 0;
        var bobbingTimer = 0;

        var fpvGunGroup, tpvPlayerModel;
        var collidableMeshes = []; // Deferred visual objects used to compute strict bounding boxes
        var collidableBoxes = []; // strict physical collision shapes
        var houseInteriorBoxes = []; // trigger shapes to activate house interior hiding stealth
        var interactiveDoors = []; // dynamic interactive hinged doors
        var animatedMeshes = [];
        var dynamicMuzzleLight = null;

        var waterPlaneY = -1.5; // Swimmable water boundary plane height
        var MAX_PLAYERS = 16;
        var particles = [];
        var bulletTraces = [];

        // Form restorations
        document.getElementById('username-input').value = myName;
        document.getElementById('country-input').value = myCountry;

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

            spawnPlayerOnIsland();
            networkSyncInterval = setInterval(syncWithServer, 100);
        });

        init();
        animate();

        function init() {
            camera = new THREE.PerspectiveCamera(70, window.innerWidth / window.innerHeight, 0.05, 1000);
            scene = new THREE.Scene();

            ambientLight = new THREE.AmbientLight(0xffffff, 1.2);
            scene.add(ambientLight);

            directionalLight = new THREE.DirectionalLight(0xffecd2, 1.6);
            directionalLight.position.set(80, 180, 50);
            directionalLight.castShadow = true;
            directionalLight.shadow.mapSize.width = 1024;
            directionalLight.shadow.mapSize.height = 1024;
            directionalLight.shadow.bias = -0.0002;
            scene.add(directionalLight);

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

            buildCartoonFortniteMap();
            buildFpvViewmodel();
            buildTpvPlayerModel();
            setupControls();

            renderer = new THREE.WebGLRenderer({ antialias: true, powerPreference: "high-performance" });
            renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
            renderer.setSize(window.innerWidth, window.innerHeight);
            renderer.shadowMap.enabled = true;
            renderer.shadowMap.type = THREE.PCFSoftShadowMap;
            renderer.toneMapping = THREE.ACESFilmicToneMapping;
            renderer.toneMappingExposure = 1.0;
            
            document.getElementById('game-container').appendChild(renderer.domElement);
            window.addEventListener('resize', onWindowResize);

            updateViewMode();
            updateHUD();
        }

        function toggleTheme(dark) {
            isDarkMode = dark;
            localStorage.setItem('standoff_dark_mode', dark ? 'true' : 'false');
            
            var body = document.body;
            var lightBtn = document.getElementById('theme-light-btn');
            var darkBtn = document.getElementById('theme-dark-btn');

            if (dark) {
                body.classList.remove('light-theme');
                darkBtn.classList.add('active');
                lightBtn.classList.remove('active');
            } else {
                body.classList.add('light-theme');
                lightBtn.classList.add('active');
                darkBtn.classList.remove('active');
            }

            if (scene) {
                applyThreeTheme(dark);
            }
        }

        function applyThreeTheme(dark) {
            if (dark) {
                scene.background = new THREE.Color('#0a0c16');
                scene.fog = new THREE.FogExp2('#0a0c16', 0.005);
                ambientLight.color.setHex(0x24283d);
                ambientLight.intensity = 1.1;
                directionalLight.color.setHex(0xfda4af);
                directionalLight.intensity = 1.4;
            } else {
                scene.background = new THREE.Color('#7dd3fc'); // ultra-bright Fortnite sky blue
                scene.fog = new THREE.FogExp2('#bae6fd', 0.0035);
                ambientLight.color.setHex(0xffffff);
                ambientLight.intensity = 1.4;
                directionalLight.color.setHex(0xffedd5);
                directionalLight.intensity = 1.8;
            }
        }

        // --- MATH HILLS HEIGHT GENERATION ---
        function getTerrainHeight(x, z) {
            var distance = Math.sqrt(x*x + z*z);
            if (distance > 180) return -4.0; // underwater ocean zone

            var height = 0;

            // Rolling green hills math
            height += Math.sin(x * 0.05) * Math.cos(z * 0.05) * 4.5;
            height += Math.cos(x * 0.025) * Math.sin(z * 0.025) * 2.5;

            // Dirt path carve paths (make dirt pathway slightly flat)
            var onPath1 = Math.abs(x - z) < 4;
            if (onPath1) {
                height = height * 0.6; // Flatten the paths slightly
            }

            // Beach declines near boundaries
            if (distance > 120) {
                var factor = (distance - 120) / 60;
                height = THREE.MathUtils.lerp(height, -3.2, factor);
            }

            return Math.max(-3.5, height);
        }

        // --- WORLD GENERATOR ---
        function buildCartoonFortniteMap() {
            // High Saturation stylized terrain mesh
            var canvas = document.createElement('canvas');
            canvas.width = 128; canvas.height = 128;
            var ctx = canvas.getContext('2d');
            ctx.fillStyle = '#22c55e'; ctx.fillRect(0,0,128,128); // Vibrant grass
            ctx.fillStyle = '#15803d';
            for (var i=0; i<30; i++) {
                ctx.beginPath();
                ctx.arc(Math.random()*128, Math.random()*128, 4 + Math.random()*10, 0, Math.PI*2);
                ctx.fill();
            }
            var terrainTex = new THREE.CanvasTexture(canvas);
            terrainTex.wrapS = THREE.RepeatWrapping;
            terrainTex.wrapT = THREE.RepeatWrapping;
            terrainTex.repeat.set(120, 120);

            var terrainGeo = new THREE.PlaneGeometry(360, 360, 90, 90);
            terrainGeo.rotateX(-Math.PI / 2);

            var posAttr = terrainGeo.attributes.position;
            for (var i = 0; i < posAttr.count; i++) {
                var px = posAttr.getX(i);
                var pz = posAttr.getZ(i);
                posAttr.setY(i, getTerrainHeight(px, pz));
            }
            terrainGeo.computeVertexNormals();

            var terrainMat = new THREE.MeshStandardMaterial({
                map: terrainTex,
                roughness: 0.9,
                metalness: 0.05,
                flatShading: true
            });
            var terrainMesh = new THREE.Mesh(terrainGeo, terrainMat);
            terrainMesh.receiveShadow = true;
            scene.add(terrainMesh);

            // Swimmable water plane (transparent blue water)
            var waterGeo = new THREE.PlaneGeometry(800, 800);
            var waterMat = new THREE.MeshStandardMaterial({
                color: 0x06b6d4, // glowing bright cyan swimmable water
                roughness: 0.1,
                metalness: 0.7,
                transparent: true,
                opacity: 0.72
            });
            var water = new THREE.Mesh(waterGeo, waterMat);
            water.rotation.x = -Math.PI/2;
            water.position.y = waterPlaneY;
            scene.add(water);

            // Climbing dirt pathways (visual overlays)
            for (var pathZ = -80; pathZ <= 80; pathZ += 20) {
                createDirtPathway(pathZ, pathZ);
            }

            // Interactive houses with full interiors & hinged doors in one safe flat line
            createLinearHouseVillage();

            // Dynamic Cover props
            distributeEnvironmentProps();

            // CRITICAL: Force scene world matrix update before calculating absolute colliders!
            // This prevents all objects bounding boxes from centering at (0,0,0) and causing black-screen void traps.
            scene.updateMatrixWorld(true);

            // Populate all strict collision boxes cleanly
            collidableBoxes = [];
            collidableMeshes.forEach(function(mesh) {
                var box = new THREE.Box3().setFromObject(mesh);
                collidableBoxes.push(box);
            });
        }

        // --- CLIMBING DIRT PATHWAY OVERLAY ---
        function createDirtPathway(x, z) {
            var y = getTerrainHeight(x, z) + 0.05;
            var pathGeo = new THREE.BoxGeometry(6, 0.1, 12);
            var pathMat = new THREE.MeshStandardMaterial({ color: 0xd97706, roughness: 0.95 }); // brown dirt
            var path = new THREE.Mesh(pathGeo, pathMat);
            path.position.set(x, y, z);
            path.rotation.y = Math.PI / 4;
            scene.add(path);
        }


        function findSafeHouseSpot(targetX, lineZ) {
            var best = { x: targetX, z: lineZ, y: getTerrainHeight(targetX, lineZ), score: 999999 };
            for (var dx = -10; dx <= 10; dx += 2) {
                for (var dz = -4; dz <= 4; dz += 2) {
                    var x = targetX + dx;
                    var z = lineZ + dz;
                    var y = getTerrainHeight(x, z);
                    var dist = Math.sqrt(x*x + z*z);
                    var slopeX = Math.abs(getTerrainHeight(x + 2, z) - getTerrainHeight(x - 2, z));
                    var slopeZ = Math.abs(getTerrainHeight(x, z + 2) - getTerrainHeight(x, z - 2));
                    var safeLand = dist < 105 && y > waterPlaneY + 1.1 && y < 1.35 && slopeX < 0.9 && slopeZ < 0.9;
                    if (!safeLand) continue;
                    var score = Math.abs(dx) + Math.abs(dz) + Math.abs(y) * 2 + slopeX + slopeZ;
                    if (score < best.score) best = { x: x, z: z, y: y, score: score };
                }
            }
            return best;
        }

        function createHouseFoundationPad(x, y, z) {
            var pad = new THREE.Mesh(
                new THREE.BoxGeometry(13.5, 0.35, 12.5),
                new THREE.MeshStandardMaterial({ color: 0x22c55e, roughness: 0.95 })
            );
            pad.position.set(x, y - 0.18, z);
            pad.receiveShadow = true;
            scene.add(pad);
        }

        function createLinearHouseVillage() {
            var lineZ = 6;
            var houseXs = [-48, -24, 0, 24, 48];
            for (var i = 0; i < houseXs.length; i++) {
                var spot = findSafeHouseSpot(houseXs[i], lineZ);
                createHouseFoundationPad(spot.x, spot.y, spot.z);
                createDetailedStealthHouse(spot.x, spot.z, 0);
            }
        }

        // --- FULLY DETAILED STEALTH HOUSE (INTERIOR + HINGED DOORS) ---
        function createDetailedStealthHouse(hx, hz, rotY) {
            var hy = getTerrainHeight(hx, hz);
            var houseGroup = new THREE.Group();
            houseGroup.position.set(hx, hy, hz);
            houseGroup.rotation.y = rotY;

            // Walkable wooden floor
            var floor = new THREE.Mesh(new THREE.BoxGeometry(10, 0.2, 10), new THREE.MeshStandardMaterial({ color: 0xb45309, roughness: 0.8 }));
            floor.position.y = 0.1;
            floor.receiveShadow = true;
            houseGroup.add(floor);

            // Left Wall
            var wallLeft = new THREE.Mesh(new THREE.BoxGeometry(0.3, 4.0, 10), new THREE.MeshStandardMaterial({ color: 0xddc3a5, roughness: 0.9 }));
            wallLeft.position.set(-4.85, 2, 0);
            wallLeft.castShadow = true;
            wallLeft.receiveShadow = true;
            houseGroup.add(wallLeft);
            collidableMeshes.push(wallLeft);

            // Right Wall
            var wallRight = new THREE.Mesh(new THREE.BoxGeometry(0.3, 4.0, 10), new THREE.MeshStandardMaterial({ color: 0xddc3a5, roughness: 0.9 }));
            wallRight.position.set(4.85, 2, 0);
            wallRight.castShadow = true;
            wallRight.receiveShadow = true;
            houseGroup.add(wallRight);
            collidableMeshes.push(wallRight);

            // Back Wall
            var wallBack = new THREE.Mesh(new THREE.BoxGeometry(10, 4.0, 0.3), new THREE.MeshStandardMaterial({ color: 0xddc3a5, roughness: 0.9 }));
            wallBack.position.set(0, 2, -4.85);
            wallBack.castShadow = true;
            wallBack.receiveShadow = true;
            houseGroup.add(wallBack);
            collidableMeshes.push(wallBack);

            // Front Wall with open doorway (broken into two sides left and right of door)
            var wallFrontLeft = new THREE.Mesh(new THREE.BoxGeometry(3.5, 4.0, 0.3), new THREE.MeshStandardMaterial({ color: 0xddc3a5, roughness: 0.9 }));
            wallFrontLeft.position.set(-3.25, 2, 4.85);
            wallFrontLeft.castShadow = true;
            houseGroup.add(wallFrontLeft);
            collidableMeshes.push(wallFrontLeft);

            var wallFrontRight = new THREE.Mesh(new THREE.BoxGeometry(3.5, 4.0, 0.3), new THREE.MeshStandardMaterial({ color: 0xddc3a5, roughness: 0.9 }));
            wallFrontRight.position.set(3.25, 2, 4.85);
            wallFrontRight.castShadow = true;
            houseGroup.add(wallFrontRight);
            collidableMeshes.push(wallFrontRight);

            var wallFrontTop = new THREE.Mesh(new THREE.BoxGeometry(3.0, 1.2, 0.3), new THREE.MeshStandardMaterial({ color: 0xddc3a5, roughness: 0.9 }));
            wallFrontTop.position.set(0, 3.4, 4.85);
            houseGroup.add(wallFrontTop);

            // Roof
            var roof = new THREE.Mesh(new THREE.ConeGeometry(8.5, 4.0, 4), new THREE.MeshStandardMaterial({ color: 0xb91c1c, roughness: 0.8 }));
            roof.position.y = 4.0 + 2.0;
            roof.rotation.y = Math.PI/4;
            roof.castShadow = true;
            houseGroup.add(roof);

            // --- FUNCTIONAL HINGED DOOR SYSTEM ---
            var doorPivot = new THREE.Group();
            doorPivot.position.set(-1.5, 1.4, 4.85); // Hinge joint edge
            
            var doorPanel = new THREE.Mesh(new THREE.BoxGeometry(3.0, 2.8, 0.18), new THREE.MeshStandardMaterial({ color: 0x78350f, roughness: 0.85 }));
            doorPanel.position.set(1.5, 0, 0); // Offset panel to hinge rotates cleanly
            doorPanel.castShadow = true;
            doorPivot.add(doorPanel);
            
            houseGroup.add(doorPivot);
            
            // Register door so it swings open dynamically in proximity range
            interactiveDoors.push({
                pivot: doorPivot,
                worldHingePos: new THREE.Vector3(),
                isOpen: false,
                angle: 0
            });

            // Interior Furniture: solid wooden loot cover boxes inside
            var lootBox = new THREE.Mesh(new THREE.BoxGeometry(1.8, 1.8, 1.8), new THREE.MeshStandardMaterial({ color: 0xd97706, roughness: 0.9 }));
            lootBox.position.set(2.5, 0.9, -2.5);
            lootBox.castShadow = true;
            lootBox.receiveShadow = true;
            houseGroup.add(lootBox);
            collidableMeshes.push(lootBox);

            scene.add(houseGroup);

            // Bounding box of the house interior (trigger area for stealth hiding)
            var interiorTriggerBox = new THREE.Box3(
                new THREE.Vector3(hx - 4.6, hy, hz - 4.6),
                new THREE.Vector3(hx + 4.6, hy + 3.8, hz + 4.6)
            );
            houseInteriorBoxes.push(interiorTriggerBox);
        }

        // --- DISTRIBUTE DETAILED ENVIRONMENT COVERS ---
        function distributeEnvironmentProps() {
            // Thick Cartoon Conifer Trees
            for (var i = 0; i < 75; i++) {
                var tx = (Math.random() - 0.5) * 230;
                var tz = (Math.random() - 0.5) * 230;
                var dist = Math.sqrt(tx*tx + tz*tz);
                if (dist > 140 || dist < 15) continue; // Keep clear of central base area slightly

                var ty = getTerrainHeight(tx, tz);
                if (ty < -1.4) continue; // Skip deep water levels

                createConiferCover(tx, ty, tz);
            }

            // Gray Boulders / Rocks
            for (var i = 0; i < 45; i++) {
                var rx = (Math.random() - 0.5) * 220;
                var rz = (Math.random() - 0.5) * 220;
                var ry = getTerrainHeight(rx, rz);
                if (ry < -1.4) continue;

                createBoulderCover(rx, ry, rz);
            }

            // Scattered solid wooden loot cover boxes
            for (var i = 0; i < 25; i++) {
                var bx = (Math.random() - 0.5) * 200;
                var bz = (Math.random() - 0.5) * 200;
                var by = getTerrainHeight(bx, bz);
                if (by < -1.4) continue;

                createWoodenCrateCover(bx, by, bz);
            }
        }

        function createConiferCover(x, y, z) {
            var group = new THREE.Group();
            group.position.set(x, y, z);

            var trunk = new THREE.Mesh(new THREE.CylinderGeometry(0.3, 0.45, 3.5, 6), new THREE.MeshStandardMaterial({ color: 0x451a03, roughness: 0.9 }));
            trunk.position.y = 1.75;
            trunk.castShadow = true;
            group.add(trunk);

            // Layered conical foliage (Fortnite style conifer tree)
            var layerMat = new THREE.MeshStandardMaterial({ color: 0x22c55e, roughness: 0.85, flatShading: true });
            var foil1 = new THREE.Mesh(new THREE.ConeGeometry(2.2, 3.5, 6), layerMat);
            foil1.position.y = 4.2;
            foil1.castShadow = true;
            group.add(foil1);

            var foil2 = new THREE.Mesh(new THREE.ConeGeometry(1.6, 2.8, 6), layerMat);
            foil2.position.y = 5.8;
            foil2.castShadow = true;
            group.add(foil2);

            scene.add(group);
            collidableMeshes.push(trunk);
        }

        function createBoulderCover(x, y, z) {
            var group = new THREE.Group();
            group.position.set(x, y, z);

            var rockGeo = new THREE.DodecahedronGeometry(1.4 + Math.random()*1.2, 0);
            var rockMat = new THREE.MeshStandardMaterial({ color: 0x64748b, roughness: 0.9, flatShading: true });
            var rock = new THREE.Mesh(rockGeo, rockMat);
            rock.castShadow = true;
            rock.receiveShadow = true;
            group.add(rock);

            scene.add(group);
            collidableMeshes.push(rock);
        }

        function createWoodenCrateCover(x, y, z) {
            var group = new THREE.Group();
            group.position.set(x, y + 0.8, z);

            var box = new THREE.Mesh(new THREE.BoxGeometry(1.6, 1.6, 1.6), new THREE.MeshStandardMaterial({ color: 0xd97706, roughness: 0.9 }));
            box.castShadow = true;
            box.receiveShadow = true;
            group.add(box);

            scene.add(group);
            collidableMeshes.push(box);
        }

        // --- WEAPON MODELS FOR FPV & TPV ---
        function buildFpvViewmodel() {
            fpvGunGroup = new THREE.Group();

            // 1. Assault Rifle (SCAR) - flat-top, no scope
            var rifle = new THREE.Group();
            rifle.name = "rifle";
            var rBody = new THREE.Mesh(new THREE.BoxGeometry(0.045, 0.065, 0.35), new THREE.MeshStandardMaterial({ color: 0xd97706, roughness: 0.5 }));
            var rBarrel = new THREE.Mesh(new THREE.CylinderGeometry(0.009, 0.009, 0.28), new THREE.MeshStandardMaterial({ color: 0x1e293b, metalness: 0.8 }));
            rBarrel.rotation.x = Math.PI / 2;
            rBarrel.position.set(0, 0.012, -0.3);
            rifle.add(rBody, rBarrel);

            // 2. Shotgun (Pump Action) - flat-top, no scope
            var shotgun = new THREE.Group();
            shotgun.name = "shotgun";
            shotgun.visible = false;
            var sBody = new THREE.Mesh(new THREE.BoxGeometry(0.05, 0.07, 0.42), new THREE.MeshStandardMaterial({ color: 0x475569, roughness: 0.6 }));
            var sPump = new THREE.Mesh(new THREE.BoxGeometry(0.055, 0.05, 0.16), new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.9 }));
            sPump.position.set(0, -0.03, -0.1);
            var sBarrel = new THREE.Mesh(new THREE.CylinderGeometry(0.012, 0.012, 0.3), new THREE.MeshStandardMaterial({ color: 0x0f172a, metalness: 0.9 }));
            sBarrel.rotation.x = Math.PI / 2;
            sBarrel.position.set(0, 0.015, -0.32);
            shotgun.add(sBody, sPump, sBarrel);

            // 3. Pistol - flat-top, no scope
            var pistol = new THREE.Group();
            pistol.name = "pistol";
            pistol.visible = false;
            var pSlide = new THREE.Mesh(new THREE.BoxGeometry(0.04, 0.055, 0.18), new THREE.MeshStandardMaterial({ color: 0x334155, metalness: 0.7 }));
            var pGrip = new THREE.Mesh(new THREE.BoxGeometry(0.032, 0.08, 0.045), new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.95 }));
            pGrip.position.set(0, -0.055, 0.03);
            pGrip.rotation.x = -Math.PI / 10;
            pistol.add(pSlide, pGrip);

            // 4. Sniper Rifle (AWP) - detailed, with a prominent OPTICAL SCOPE
            var sniper = new THREE.Group();
            sniper.name = "sniper";
            sniper.visible = false;
            var snBody = new THREE.Mesh(new THREE.BoxGeometry(0.042, 0.07, 0.45), new THREE.MeshStandardMaterial({ color: 0x6d28d9, roughness: 0.6 })); // Epic purple frame
            var snBarrel = new THREE.Mesh(new THREE.CylinderGeometry(0.008, 0.008, 0.52), new THREE.MeshStandardMaterial({ color: 0x0f172a, metalness: 0.9 }));
            snBarrel.rotation.x = Math.PI / 2;
            snBarrel.position.set(0, 0.01, -0.45);
            // Prominent Scope cylinders
            var snScopeMain = new THREE.Mesh(new THREE.CylinderGeometry(0.015, 0.015, 0.18), new THREE.MeshStandardMaterial({ color: 0x111111, metalness: 0.6 }));
            snScopeMain.rotation.x = Math.PI / 2;
            snScopeMain.position.set(0, 0.05, -0.06);
            var snScopeRim = new THREE.Mesh(new THREE.CylinderGeometry(0.019, 0.019, 0.04), new THREE.MeshStandardMaterial({ color: 0x06b6d4, metalness: 0.8 }));
            snScopeRim.rotation.x = Math.PI / 2;
            snScopeRim.position.set(0, 0.05, -0.15);
            sniper.add(snBody, snBarrel, snScopeMain, snScopeRim);

            fpvGunGroup.add(rifle, shotgun, pistol, sniper);
            fpvGunGroup.position.set(0.18, -0.15, -0.35);
            camera.add(fpvGunGroup);
        }

        function buildTpvPlayerModel() {
            tpvPlayerModel = new THREE.Group();

            var torso = new THREE.Mesh(new THREE.BoxGeometry(0.65, 1.1, 0.35), new THREE.MeshStandardMaterial({ color: 0xdc2626, roughness: 0.5 }));
            torso.position.y = 0.55;
            torso.castShadow = true;
            tpvPlayerModel.add(torso);

            var head = new THREE.Mesh(new THREE.SphereGeometry(0.24, 10, 10), new THREE.MeshStandardMaterial({ color: 0xfde047 }));
            head.position.y = 1.25;
            tpvPlayerModel.add(head);

            var arm = new THREE.Mesh(new THREE.BoxGeometry(0.12, 0.12, 0.45), new THREE.MeshStandardMaterial({ color: 0x991b1b }));
            arm.position.set(0.4, 0.65, -0.15);
            tpvPlayerModel.add(arm);

            tpvPlayerModel.visible = false;
            scene.add(tpvPlayerModel);
        }

        function createNetworkModelInstance() {
            var group = new THREE.Group();

            var torso = new THREE.Mesh(new THREE.BoxGeometry(0.65, 1.1, 0.35), new THREE.MeshStandardMaterial({ color: 0x2563eb, roughness: 0.5 }));
            torso.position.y = 0.55;
            torso.castShadow = true;
            group.add(torso);

            var head = new THREE.Mesh(new THREE.SphereGeometry(0.24, 10, 10), new THREE.MeshStandardMaterial({ color: 0xfef08a }));
            head.position.y = 1.25;
            group.add(head);

            var arm = new THREE.Mesh(new THREE.BoxGeometry(0.12, 0.12, 0.45), new THREE.MeshStandardMaterial({ color: 0x1e3a8a }));
            arm.position.set(0.4, 0.65, -0.15);
            group.add(arm);

            scene.add(group);
            return group;
        }

        function spawnPlayerOnIsland() {
            var tx, tz, ty;
            var attempts = 0;
            
            // Loop until a safe spawn point free of static collisions is determined
            do {
                tx = (Math.random() - 0.5) * 120;
                tz = (Math.random() - 0.5) * 120;
                ty = getTerrainHeight(tx, tz);
                player.position.set(tx, ty + 0.5, tz);
                attempts++;
            } while (checkCollision(player.position) && attempts < 100);

            player.velocity.set(0,0,0);
        }

        // --- CONTROLS SETUP ---
        function setupControls() {
            function setSittingState(value) {
                isSitting = value;
                player.isSitting = value;
                player.height = value ? player.sitHeight : player.standHeight;
                localPlayerState.isSitting = value;
                if (value) {
                    isSprinting = false;
                    document.getElementById('crosshair').classList.remove('sprinting');
                }
            }

            var onKeyDown = function(e) {
                if (!isDeployed) return;

                var handled = true;
                switch (e.code) {
                    case 'KeyW':
                    case 'ArrowUp': moveForward = true; break;
                    case 'KeyS':
                    case 'ArrowDown': moveBackward = true; break;
                    case 'KeyA':
                    case 'ArrowLeft': moveLeft = true; break;
                    case 'KeyD':
                    case 'ArrowRight': moveRight = true; break;
                    case 'ShiftLeft':
                    case 'ShiftRight':
                        if (!isSitting) {
                            isSprinting = true;
                            document.getElementById('crosshair').classList.add('sprinting');
                        }
                        break;
                    case 'Space':
                        if (!isSitting && player.isGrounded) {
                            player.velocity.y = 10.0;
                            player.isGrounded = false;
                            playSynthSound('jump');
                        }
                        break;
                    case 'ControlLeft':
                    case 'ControlRight':
                        setSittingState(true);
                        break;
                    case 'KeyC':
                        setSittingState(!isSitting);
                        break;
                    case 'KeyV':
                        isThirdPerson = !isThirdPerson;
                        updateViewMode();
                        break;
                    case 'KeyR': reload(); break;
                    case 'Digit1': switchWeapon('rifle'); break;
                    case 'Digit2': switchWeapon('shotgun'); break;
                    case 'Digit3': switchWeapon('pistol'); break;
                    case 'Digit4': switchWeapon('sniper'); break;
                    default: handled = false;
                }
                if (handled) e.preventDefault();
            };

            var onKeyUp = function(e) {
                switch (e.code) {
                    case 'KeyW':
                    case 'ArrowUp': moveForward = false; break;
                    case 'KeyS':
                    case 'ArrowDown': moveBackward = false; break;
                    case 'KeyA':
                    case 'ArrowLeft': moveLeft = false; break;
                    case 'KeyD':
                    case 'ArrowRight': moveRight = false; break;
                    case 'ShiftLeft':
                    case 'ShiftRight':
                        isSprinting = false;
                        document.getElementById('crosshair').classList.remove('sprinting');
                        break;
                    case 'ControlLeft':
                    case 'ControlRight':
                        setSittingState(false);
                        break;
                }
            };

            document.addEventListener('keydown', onKeyDown);
            document.addEventListener('keyup', onKeyUp);

            // Right click / Aim stance support (Snipe Mode)
            window.addEventListener('mousedown', function(e) {
                if (!controls.isLocked || !isDeployed) return;
                if (e.button === 0) {
                    isMouseDown = true;
                    handleShootingTrigger();
                } else if (e.button === 2) {
                    isAiming = true;
                    document.getElementById('crosshair').classList.add('aiming');
                    
                    if (currentWeaponType === 'sniper') {
                        isScoped = true;
                        document.getElementById('scope-overlay').style.display = 'block';
                        fpvGunGroup.visible = false;
                    }
                    camera.updateProjectionMatrix();
                }
            });

            window.addEventListener('mouseup', function(e) {
                if (e.button === 0) {
                    isMouseDown = false;
                } else if (e.button === 2) {
                    isAiming = false;
                    isScoped = false;
                    document.getElementById('crosshair').classList.remove('aiming');
                    document.getElementById('scope-overlay').style.display = 'none';
                    if (!isThirdPerson) fpvGunGroup.visible = true;
                    camera.updateProjectionMatrix();
                }
            });

            window.addEventListener('contextmenu', function(e) { e.preventDefault(); });
        }

        function updateViewMode() {
            var viewIndicator = document.getElementById('view-indicator');
            var rifle = fpvGunGroup.getObjectByName("rifle");
            var shotgun = fpvGunGroup.getObjectByName("shotgun");
            var pistol = fpvGunGroup.getObjectByName("pistol");
            var sniper = fpvGunGroup.getObjectByName("sniper");

            if (isThirdPerson) {
                viewIndicator.innerText = "DRITTE-PERSON-ANSICHT";
                tpvPlayerModel.visible = true;
                fpvGunGroup.visible = false;
            } else {
                viewIndicator.innerText = "EGO-PERSPEKTIVE";
                tpvPlayerModel.visible = false;
                fpvGunGroup.visible = !isScoped;
                rifle.visible = (currentWeaponType === 'rifle');
                shotgun.visible = (currentWeaponType === 'shotgun');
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
            document.getElementById('slot-4').classList.remove('active');

            if (type === 'rifle') document.getElementById('slot-1').classList.add('active');
            if (type === 'shotgun') document.getElementById('slot-2').classList.add('active');
            if (type === 'pistol') document.getElementById('slot-3').classList.add('active');
            if (type === 'sniper') document.getElementById('slot-4').classList.add('active');

            isAiming = false;
            isScoped = false;
            document.getElementById('crosshair').classList.remove('aiming');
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

        // --- SHOOTING PHYSICS & REGISTER INFLICTED DAMAGE ---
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
            currentRecoilRotX += config.recoilForce * 1.6;

            if (!isThirdPerson && !isScoped) {
                createMuzzleFlash();
            }
            playSynthSound(currentWeaponType);

            localPlayerState.shotCount++;

            var raycaster = new THREE.Raycaster();
            raycaster.setFromCamera(new THREE.Vector2(0, 0), camera);

            var targetPool = [];
            
            // Wall cover, trees, boulders blockers
            collidableBoxes.forEach(function(box) {
                var size = new THREE.Vector3(); var center = new THREE.Vector3();
                box.getSize(size); box.getCenter(center);
                var tempMesh = new THREE.Mesh(new THREE.BoxGeometry(size.x, size.y, size.z));
                tempMesh.position.copy(center); tempMesh.updateMatrixWorld();
                tempMesh.isObstacle = true;
                targetPool.push(tempMesh);
            });

            // Target Network Opponents (damage can only occur if target not hiding)
            for (var id in networkPlayers) {
                var opp = networkPlayers[id];
                // Only register opp hit shape if they aren't marked as hidden
                if (opp.data && !opp.data.isHiding) {
                    var oppHitTarget = new THREE.Mesh(new THREE.CylinderGeometry(0.55, 0.55, 1.8, 8));
                    oppHitTarget.position.copy(opp.mesh.position);
                    oppHitTarget.position.y += 0.9;
                    oppHitTarget.updateMatrixWorld();
                    oppHitTarget.isPlayerHit = true;
                    oppHitTarget.playerIdRef = id;
                    targetPool.push(oppHitTarget);
                }
            }

            var intersects = raycaster.intersectObjects(targetPool, true);
            var originPoint = isThirdPerson ? tpvPlayerModel.position.clone().add(new THREE.Vector3(0.4, 1.1, -0.15)) : fpvGunGroup.getWorldPosition(new THREE.Vector3());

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
                    setTimeout(function() { hitmarker.classList.remove('active'); }, 100);

                    if (targetPrevHealth > 0 && (targetPrevHealth - damageDealt) <= 0) {
                        localPlayerState.kills++;
                        localStorage.setItem('standoff_lifetime_kills', localPlayerState.kills);
                        displayRoundBanner("ELIMINIERT: " + networkPlayers[targetId].data.name.toUpperCase());
                    }
                    
                    playSynthSound('hit');
                    createHitParticles(hit.point, 0xef4444, 14);
                } else {
                    createHitParticles(hit.point, 0x00e5ff, 6);
                }
            } else {
                var targetPoint = new THREE.Vector3();
                raycaster.ray.at(100, targetPoint);
                createBulletTrace(originPoint, targetPoint);
            }
        }

        function createMuzzleFlash() {
            var flashGeo = new THREE.SphereGeometry(0.065, 5, 5);
            var flashMat = new THREE.MeshBasicMaterial({ color: 0x00e5ff, transparent: true, opacity: 0.95 });
            var flash = new THREE.Mesh(flashGeo, flashMat);
            
            if (currentWeaponType === 'rifle') flash.position.set(0.18, -0.14, -0.65);
            if (currentWeaponType === 'shotgun') flash.position.set(0.18, -0.15, -0.75);
            if (currentWeaponType === 'pistol') flash.position.set(0.18, -0.15, -0.55);
            if (currentWeaponType === 'sniper') flash.position.set(0.18, -0.13, -0.85);
            
            camera.add(flash);

            if (!dynamicMuzzleLight) {
                dynamicMuzzleLight = new THREE.PointLight(0x00e5ff, 5.0, 10);
                scene.add(dynamicMuzzleLight);
            }
            var worldBarrelPos = new THREE.Vector3();
            flash.getWorldPosition(worldBarrelPos);
            dynamicMuzzleLight.position.copy(worldBarrelPos);
            dynamicMuzzleLight.intensity = 6.0;

            setTimeout(function() { 
                camera.remove(flash); 
                if (dynamicMuzzleLight) dynamicMuzzleLight.intensity = 0;
            }, 50);
        }

        function createBulletTrace(from, to) {
            var geo = new THREE.BufferGeometry().setFromPoints([from, to]);
            geo.setAttribute('color', new THREE.Float32BufferAttribute([
                1.0, 0.45, 0.02,   // orange start
                1.0, 0.02, 0.00    // red end
            ], 3));
            var mat = new THREE.LineBasicMaterial({ vertexColors: true, transparent: true, opacity: 0.95 });
            var line = new THREE.Line(geo, mat);
            scene.add(line);
            bulletTraces.push({ line: line, age: 0, maxAge: 0.09 });
        }

        function createHitParticles(pos, color, count) {
            for (var i = 0; i < count; i++) {
                var pGeo = new THREE.BoxGeometry(0.09, 0.09, 0.09);
                var pMat = new THREE.MeshBasicMaterial({ color: color });
                var p = new THREE.Mesh(pGeo, pMat);
                p.position.copy(pos);
                scene.add(p);
                particles.push({
                    mesh: p,
                    velocity: new THREE.Vector3((Math.random() - 0.5) * 6, Math.random() * 4.5 + 1.2, (Math.random() - 0.5) * 6),
                    age: 0,
                    maxAge: 0.3 + Math.random() * 0.2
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
                <h1 style="color:#ef4444; text-shadow:0 0 15px rgba(239, 68, 68, 0.4)">#2 PLATZIERUNG</h1>
                <p style="color:var(--text-body); margin-bottom: 25px;">Kondition auf 0 gesunken!</p>
                <button id="redeploy-btn" style="background:#8b5cf6; color:#fff; padding:14px 32px; font-weight:900; border:none; border-radius:12px; font-size:1.1em; cursor:pointer; width:100%; transition: all 0.2s var(--ease-out-expo);">ERNEUT BEITRETEN</button>
            `;

            document.getElementById('redeploy-btn').addEventListener('click', function() {
                localPlayerState.resetHealth = true;
                player.health = 100;
                localPlayerState.health = 100;
                
                weaponState.rifle.ammo = WEAPONS_DATA.rifle.ammoMax;
                weaponState.shotgun.ammo = WEAPONS_DATA.shotgun.ammoMax;
                weaponState.pistol.ammo = WEAPONS_DATA.pistol.ammoMax;
                weaponState.sniper.ammo = WEAPONS_DATA.sniper.ammoMax;

                isDeployed = true;
                controls.lock();
                spawnPlayerOnIsland();
                updateHUD();
            });
        }

        function damagePlayer(amount) {
            // ONLY vulnerable if we are not hiding in stealth areas.
            if (player.isHiding) return;

            player.health = Math.max(0, player.health - amount);
            playSynthSound('hit');
            updateHUD();

            var hpPanel = document.getElementById('health-panel');
            hpPanel.style.transform = 'scale(1.15)';
            setTimeout(function() { hpPanel.style.transform = 'scale(1.0)'; }, 100);

            var flash = document.getElementById('damage-flash');
            flash.style.opacity = '1';
            setTimeout(function() { flash.style.opacity = '0'; }, 200);

            tpvPlayerModel.traverse(function(node) {
                if (node.isMesh && node.material && node.material.color) node.material.color.setHex(0xff0000);
            });
            setTimeout(function() {
                tpvPlayerModel.traverse(function(node) {
                    if (node.isMesh && node.material && node.material.color) node.material.color.setHex(0xdc2626);
                });
            }, 120);

            if (player.health <= 0) {
                registerLocalDeath();
            }
        }

        // --- RIGID SOLID OBJECT COLLISION BOUNDARIES ---
        function checkCollision(pos) {
            var pRad = player.radius;
            // Strict 3D Bounding box of the player
            var playerBox = new THREE.Box3(
                new THREE.Vector3(pos.x - pRad, pos.y, pos.z - pRad),
                new THREE.Vector3(pos.x + pRad, pos.y + player.height, pos.z + pRad)
            );

            // Water barrier limit
            var dist = Math.sqrt(pos.x*pos.x + pos.z*pos.z);
            if (dist > 175) return true; 

            // Intersect static collidable geometry (trees, boulders, house walls, crates)
            for (var i = 0; i < collidableBoxes.length; i++) {
                if (playerBox.intersectsBox(collidableBoxes[i])) {
                    return true;
                }
            }
            return false;
        }

        // --- HTTP STATE-BROKER SYNCHRONIZER ---
        function syncWithServer() {
            localPlayerState.x = player.position.x;
            localPlayerState.y = player.position.y;
            localPlayerState.z = player.position.z;
            localPlayerState.health = player.health;
            localPlayerState.isHiding = player.isHiding; // Sync hiding state to network
            localPlayerState.isSitting = player.isSitting;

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
                if (!db[myId] && Object.keys(db).length >= MAX_PLAYERS) {
                    displayRoundBanner('SERVER VOLL: MAX 16 SPIELER');
                    return;
                }
                processServerDatabase(db);
            })
            .catch(function(err) {
                console.error("LAN Broker connection drop: ", err);
            });
        }

        function processServerDatabase(db) {
            var leaderboardHtml = '';
            var activeIds = {};

            var sortedList = Object.keys(db).map(function(k) { return db[k]; });
            sortedList.sort(function(a, b) { return (b.kills || 0) - (a.kills || 0); });
            sortedList = sortedList.slice(0, MAX_PLAYERS);

            sortedList.forEach(function(pData) {
                var isMe = pData.id === myId;
                var tag = pData.country || "";
                leaderboardHtml += `
                    <div class="leaderboard-row" style="${isMe ? 'color: var(--brand-accent); font-weight:900;' : ''}">
                        <span style="max-width:115px; overflow:hidden; text-overflow:ellipsis;">${tag} ${pData.name}</span>
                        <span>${pData.kills || 0} K</span>
                    </div>
                `;
            });
            document.getElementById('leaderboard-list').innerHTML = leaderboardHtml;

            var allowed = {};
            sortedList.forEach(function(pData) { allowed[pData.id] = true; });

            for (var key in db) {
                if (!allowed[key]) continue;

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
                    op.mesh.scale.y += ((netData.isSitting ? 0.62 : 1.0) - op.mesh.scale.y) * 0.25;

                    // Apply transparency & label hiding if enemy is in hiding state
                    if (netData.isHiding) {
                        op.mesh.traverse(function(node) {
                            if (node.isMesh) {
                                node.material.transparent = true;
                                node.material.opacity = 0.08;
                            }
                        });
                        op.labelEl.style.opacity = '0';
                    } else {
                        op.mesh.traverse(function(node) {
                            if (node.isMesh) {
                                node.material.transparent = false;
                                node.material.opacity = 1.0;
                            }
                        });
                        op.labelEl.style.opacity = '1';
                    }

                    if (netData.shotCount > op.localShotCount) {
                        var opponentBarrel = op.mesh.position.clone().add(new THREE.Vector3(0.4, netData.isSitting ? 0.45 : 0.85, -0.15));
                        var directionVector = new THREE.Vector3(Math.sin(netData.yaw), 0, Math.cos(netData.yaw));
                        var lineEnd = opponentBarrel.clone().addScaledVector(directionVector, 50);
                        createBulletTrace(opponentBarrel, lineEnd);
                        playSynthSound(netData.activeWeapon || 'rifle');
                        op.mesh.rotation.z = -0.08;
                        setTimeout(function(meshRef) { if (meshRef) meshRef.rotation.z = 0; }, 90, op.mesh);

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

        // --- FRAME CYCLE ANIMATOR ---
        function animate() {
            requestAnimationFrame(animate);

            var time = performance.now();
            var delta = (time - prevTime) / 1000;
            prevTime = time;

            if (delta > 0.1) delta = 0.1; // Limit frame jumps

            frameCount++;
            if (time >= fpsLastTime + 1000) {
                fps = Math.round((frameCount * 1000) / (time - fpsLastTime));
                document.getElementById('fps-counter').innerText = fps + " FPS";
                frameCount = 0;
                fpsLastTime = time;
            }

            if (isDeployed) {
                // Decay velocity friction
                player.velocity.x -= player.velocity.x * 9.0 * delta;
                player.velocity.z -= player.velocity.z * 9.0 * delta;
                player.velocity.y -= 9.8 * 3.3 * delta; // Gravity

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

                    player.isSitting = isSitting;
                    player.height = isSitting ? player.sitHeight : player.standHeight;

                    // Speed calculation
                    var currentSpeed = isSitting ? 2.2 : 5.8;
                    if (isSprinting && moveForward && !isSitting) {
                        currentSpeed = 10.0;
                        if (!isScoped) camera.fov += (80 - camera.fov) * 0.1;
                        if (isCurrentlyMoving) bobbingTimer += delta * 15;
                    } else {
                        if (!isScoped) camera.fov += (70 - camera.fov) * 0.1;
                        if (isCurrentlyMoving) bobbingTimer += delta * (isSitting ? 4 : 9);
                    }

                    // Strict Camera FOV Aim stances
                    if (isAiming) {
                        if (currentWeaponType === 'sniper') {
                            camera.fov += (15 - camera.fov) * 0.18; // Snipe high-zoom
                        } else {
                            camera.fov += (70 - camera.fov) * 0.1; // No zoom for other weapons
                        }
                    }
                    camera.updateProjectionMatrix();

                    // --- STEALTH & HIDING MECHANIC DETERMINATIONS ---
                    var isCurrentlyHiding = false;

                    // 1. Water zone hiding check
                    if (player.position.y <= waterPlaneY - 0.1) {
                        isCurrentlyHiding = true;
                    }

                    // 2. House interiors hiding check
                    var localPlayerBox = new THREE.Box3(
                        new THREE.Vector3(player.position.x - player.radius, player.position.y, player.position.z - player.radius),
                        new THREE.Vector3(player.position.x + player.radius, player.position.y + player.height, player.position.z + player.radius)
                    );

                    for (var i = 0; i < houseInteriorBoxes.length; i++) {
                        if (localPlayerBox.intersectsBox(houseInteriorBoxes[i])) {
                            isCurrentlyHiding = true;
                            break;
                        }
                    }

                    player.isHiding = isCurrentlyHiding;

                    // Visual feedback for local player hiding
                    var stealthBadge = document.getElementById('stealth-badge');
                    if (player.isHiding) {
                        stealthBadge.style.display = 'block';
                        // Make local player model transparent in 3rd person
                        tpvPlayerModel.traverse(function(node) {
                            if (node.isMesh) {
                                node.material.transparent = true;
                                node.material.opacity = 0.3;
                            }
                        });
                    } else {
                        stealthBadge.style.display = 'none';
                        tpvPlayerModel.traverse(function(node) {
                            if (node.isMesh) {
                                node.material.transparent = false;
                                node.material.opacity = 1.0;
                            }
                        });
                    }

                    // --- SLIDING PHYSICS RESOLUTIONS ---
                    // Resolve X separately to enable smooth wall sliding
                    var deltaX = moveVec.x * currentSpeed * delta;
                    var testPosX = player.position.clone(); testPosX.x += deltaX;
                    if (!checkCollision(testPosX)) {
                        player.position.x = testPosX.x;
                    }

                    // Resolve Z separately
                    var deltaZ = moveVec.z * currentSpeed * delta;
                    var testPosZ = player.position.clone(); testPosZ.z += deltaZ;
                    if (!checkCollision(testPosZ)) {
                        player.position.z = testPosZ.z;
                    }

                    player.position.y += player.velocity.y * delta;
                    var groundY = getTerrainHeight(player.position.x, player.position.z);
                    if (player.position.y < groundY) {
                        player.position.y = groundY;
                        player.velocity.y = 0;
                        player.isGrounded = true;
                    }
                    tpvPlayerModel.scale.y += ((isSitting ? 0.62 : 1.0) - tpvPlayerModel.scale.y) * 0.25;

                    // Intercept & swing open interactive hinged doors smoothly
                    for (var d = 0; d < interactiveDoors.length; d++) {
                        var door = interactiveDoors[d];
                        // Convert local joint relative offset coordinates to absolute world spaces
                        door.pivot.getWorldPosition(door.worldHingePos);
                        var distToJoint = player.position.distanceTo(door.worldHingePos);

                        if (distToJoint < 4.0) {
                            door.isOpen = true;
                            door.angle += (Math.PI/2 - door.angle) * 0.12; // rotate open 90 degrees
                        } else {
                            door.isOpen = false;
                            door.angle += (0 - door.angle) * 0.12; // rotate closed
                        }
                        door.pivot.rotation.y = door.angle;
                    }

                    // Recoil decays
                    swayAmountX += (mouseXDelta * -0.0006 - swayAmountX) * 0.15;
                    swayAmountY += (mouseYDelta * -0.0006 - swayAmountY) * 0.15;
                    mouseXDelta = 0;
                    mouseYDelta = 0;

                    currentRecoilZ += (0 - currentRecoilZ) * 0.1;
                    currentRecoilRotX += (0 - currentRecoilRotX) * 0.1;

                    if (isThirdPerson) {
                        var backDir = cameraDir.clone().negate();
                        var playerEye = player.position.clone().add(new THREE.Vector3(0, isSitting ? 0.95 : 1.4, 0));
                        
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
                        camera.position.y += (isSitting ? 0.95 : 1.55);

                        if (isCurrentlyMoving && player.isGrounded) {
                            var bobFactor = isSprinting ? 0.075 : 0.045;
                            camera.position.y += Math.sin(bobbingTimer) * (bobFactor * 0.5);
                            camera.position.x += Math.cos(bobbingTimer * 0.5) * (bobFactor * 0.4);
                        }

                        if (!isScoped) {
                            fpvGunGroup.position.x = 0.18 + swayAmountX;
                            fpvGunGroup.position.y = (isSitting ? -0.22 : -0.15) + swayAmountY;
                            fpvGunGroup.position.z = -0.35 + currentRecoilZ;
                            
                            fpvGunGroup.rotation.y = swayAmountX * 1.5;
                            fpvGunGroup.rotation.x = -currentRecoilRotX + (swayAmountY * 1.5);
                        }
                    }
                } else {
                    camera.position.copy(player.position);
                    camera.position.y += (isSitting ? 0.95 : 1.55);
                }
            } else {
                camera.position.copy(player.position);
                camera.position.y += (isSitting ? 0.95 : 1.55);
            }

            // Interpolate remote players
            for (var id in networkPlayers) {
                var op = networkPlayers[id];
                op.mesh.position.lerp(op.targetPos, 0.25);
                op.mesh.rotation.y = THREE.MathUtils.lerp(op.mesh.rotation.y, op.targetYaw + Math.PI, 0.25);

                var screenPos = op.mesh.position.clone();
                screenPos.y += 2.0;
                screenPos.project(camera);

                if (screenPos.z > 1 || op.data.isHiding) {
                    op.labelEl.style.opacity = '0'; // Completely hide remote name tags if they are hiding
                } else {
                    op.labelEl.style.opacity = '1';
                    var screenX = (screenPos.x *  .5 + .5) * window.innerWidth;
                    var screenY = (screenPos.y * -.5 + .5) * window.innerHeight;
                    op.labelEl.style.left = screenX + 'px';
                    op.labelEl.style.top = screenY + 'px';
                }
            }

            // Animate local indicators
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