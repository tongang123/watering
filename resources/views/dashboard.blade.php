<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>AquaFlow - Smart Watering Dashboard</title>
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Outfit:wght@400;600;700;800&display=swap" rel="stylesheet">
    <!-- FontAwesome for Premium Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Chart.js for beautiful charts -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <!-- Custom Style Sheet -->
    <link rel="stylesheet" href="{{ request()->getBasePath() }}/css/dashboard.css">
</head>
<body>
    <div class="background-glows">
        <div class="glow glow-1"></div>
        <div class="glow glow-2"></div>
        <div class="glow glow-3"></div>
    </div>

    <div class="dashboard-wrapper">
        <!-- HEADER -->
        <header class="main-header">
            <div class="brand">
                <div class="logo-container">
                    <i class="fa-solid fa-droplet logo-icon"></i>
                </div>
                <div class="brand-text">
                    <h1>AquaFlow</h1>
                    <span class="subtitle">Smart Irrigation Monitor</span>
                </div>
            </div>
            
            <div class="header-status">
                <div id="connection-status" class="status-badge offline">
                    <span class="status-pulse"></span>
                    <span class="status-text">Checking connection...</span>
                </div>
                <button id="refresh-btn" class="icon-btn" title="Force Refresh">
                    <i class="fa-solid fa-arrows-rotate"></i>
                </button>
            </div>
        </header>

        <!-- TOP LEVEL WARNING BOX -->
        <div id="tank-warning-banner" class="alert-banner hidden">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <span><strong>CRITICAL ALERT:</strong> Water tank is empty! The pump has been disabled automatically for safety. Please refill.</span>
        </div>

        <main class="dashboard-content">
            <!-- SENSOR GRID -->
            <section class="sensor-grid">
                <!-- SOIL MOISTURE CARD -->
                <div class="glass-card sensor-card" id="card-moisture">
                    <div class="card-header">
                        <h3>Soil Moisture</h3>
                        <i class="fa-solid fa-seedling header-icon"></i>
                    </div>
                    <div class="card-body gauge-body">
                        <div class="radial-gauge-container">
                            <svg class="radial-gauge" viewBox="0 0 120 120">
                                <circle class="gauge-bg" cx="60" cy="60" r="50"></circle>
                                <circle id="moisture-gauge-fill" class="gauge-fill" cx="60" cy="60" r="50"></circle>
                            </svg>
                            <div class="gauge-text">
                                <span id="moisture-percentage" class="percentage-val">--%</span>
                                <span id="moisture-label" class="label-val">Reading...</span>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer">
                        <span class="footer-note">Raw Value: <strong id="moisture-raw">--</strong> (0-4095)</span>
                    </div>
                </div>

                <!-- RAIN SENSOR CARD -->
                <div class="glass-card sensor-card" id="card-rain">
                    <div class="card-header">
                        <h3>Weather Status</h3>
                        <i class="fa-solid fa-cloud-sun header-icon"></i>
                    </div>
                    <div class="card-body center-body">
                        <div class="weather-visual">
                            <div id="weather-icon-container" class="weather-icon sun-glowing">
                                <i class="fa-solid fa-sun"></i>
                            </div>
                            <span id="rain-status-text" class="status-highlight">No Rain</span>
                        </div>
                    </div>
                    <div class="card-footer">
                        <span class="footer-note">Sensor State: <strong id="rain-raw-pin">HIGH</strong></span>
                    </div>
                </div>

                <!-- WATER LEVEL CARD -->
                <div class="glass-card sensor-card" id="card-tank">
                    <div class="card-header">
                        <h3>Water Supply</h3>
                        <i class="fa-solid fa-glass-water header-icon"></i>
                    </div>
                    <div class="card-body tank-body">
                        <div class="tank-visual-container">
                            <div class="tank-housing">
                                <div id="tank-water-fill" class="tank-water">
                                    <div class="wave"></div>
                                </div>
                            </div>
                            <div class="tank-labels">
                                <span id="tank-status-badge" class="badge ok">OK</span>
                                <span id="tank-percent-text">100% Full</span>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer">
                        <span class="footer-note">State Pin: <strong id="tank-raw-pin">LOW</strong></span>
                    </div>
                </div>

                <!-- PUMP STATUS CARD -->
                <div class="glass-card sensor-card" id="card-pump">
                    <div class="card-header">
                        <h3>Watering Pump</h3>
                        <i class="fa-solid fa-rotate header-icon"></i>
                    </div>
                    <div class="card-body center-body">
                        <div class="pump-visual">
                            <div id="pump-spinner" class="pump-icon-container">
                                <i class="fa-solid fa-fan"></i>
                            </div>
                            <div class="pump-badge-container">
                                <span id="pump-status-badge" class="badge-status off">OFF</span>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer">
                        <span class="footer-note" id="pump-status-note">Active Watering: OFF</span>
                    </div>
                </div>
            </section>

            <!-- HISTORY CHART SECTION -->
            <section class="chart-section">
                <div class="glass-card chart-card">
                    <div class="card-header">
                        <h3>Moisture History & Watering Intervals</h3>
                        <div class="header-actions">
                            <span class="chart-legend-item"><span class="legend-color moisture-color"></span> Moisture %</span>
                            <span class="chart-legend-item"><span class="legend-color pump-color"></span> Pump ON</span>
                        </div>
                    </div>
                    <div class="card-body chart-body">
                        <div class="chart-canvas-container">
                            <canvas id="moisture-history-chart"></canvas>
                        </div>
                    </div>
                </div>
            </section>

            <!-- CONTROLS & LOGS GRID -->
            <section class="control-log-grid">
                <!-- CONTROLS -->
                <div class="glass-card control-card">
                    <div class="card-header">
                        <h3>System Controls</h3>
                        <i class="fa-solid fa-sliders header-icon"></i>
                    </div>
                    <div class="card-body control-body">
                        <!-- AUTO MODE TOGGLE -->
                        <div class="control-row">
                            <div class="control-desc">
                                <span class="control-title">Automatic Watering Mode</span>
                                <span class="control-help">Water automatically based on moisture sensors or schedules.</span>
                            </div>
                            <div class="toggle-switch-container">
                                <label class="switch">
                                    <input type="checkbox" id="auto-mode-toggle">
                                    <span class="slider round"></span>
                                </label>
                            </div>
                        </div>

                        <hr class="control-divider">

                        <!-- PUMP MANUAL CONTROL -->
                        <div class="control-row" id="manual-control-row">
                            <div class="control-desc">
                                <span class="control-title">Manual Pump Switch</span>
                                <span class="control-help" id="manual-pump-help">Manually override and trigger watering. Disabled in Auto mode.</span>
                            </div>
                            <div class="toggle-switch-container">
                                <label class="switch">
                                    <input type="checkbox" id="manual-pump-toggle" disabled>
                                    <span class="slider round"></span>
                                </label>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer bg-light-card">
                        <span class="footer-note info"><i class="fa-solid fa-circle-info"></i> Auto Mode automatically overrides Manual state.</span>
                    </div>
                </div>

                <!-- WATERING SCHEDULER -->
                <div class="glass-card schedule-card">
                    <div class="card-header">
                        <h3>Watering Scheduler</h3>
                        <i class="fa-solid fa-calendar-days header-icon"></i>
                    </div>
                    <div class="card-body schedule-body">
                        <!-- ADD SCHEDULE FORM -->
                        <form id="add-schedule-form" class="schedule-form">
                            <div class="form-inputs">
                                <div class="input-group">
                                    <label for="schedule-time">Start Time</label>
                                    <input type="time" id="schedule-time" required>
                                </div>
                                <div class="input-group">
                                    <label for="schedule-duration">Duration (mins)</label>
                                    <input type="number" id="schedule-duration" min="1" max="1440" placeholder="10" required>
                                </div>
                                <button type="submit" class="add-btn" title="Add Schedule">
                                    <i class="fa-solid fa-plus"></i>
                                </button>
                            </div>
                        </form>

                        <hr class="control-divider">

                        <!-- SCHEDULES LIST -->
                        <div class="schedules-list-wrapper">
                            <ul id="schedules-list" class="schedules-list">
                                <!-- Populated dynamically -->
                                <li class="schedule-empty-msg">No active watering schedules.</li>
                            </ul>
                        </div>
                    </div>
                    <div class="card-footer bg-light-card">
                        <span class="footer-note info"><i class="fa-solid fa-circle-info"></i> Runs only when System Mode is set to Auto.</span>
                    </div>
                </div>

                <!-- EVENT HISTORY LOG -->
                <div class="glass-card log-card">
                    <div class="card-header">
                        <h3>System Activity Log</h3>
                        <div class="header-actions">
                            <button id="clear-log-btn" class="text-btn">Clear Log</button>
                            <i class="fa-solid fa-list-ul header-icon"></i>
                        </div>
                    </div>
                    <div class="card-body log-body">
                        <div id="log-list" class="log-entries">
                            <div class="log-entry system">
                                <span class="log-time">--:--:--</span>
                                <span class="log-msg">Initialising monitoring system...</span>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </main>

        <footer class="main-footer">
            <p>ESP32-Smart Watering Web Dashboard &copy; 2026. Made with <i class="fa-solid fa-heart text-danger"></i> using Laravel.</p>
        </footer>
    </div>

    <!-- Script file -->
    <script>
        const APP_URL = "{{ request()->getSchemeAndHttpHost() }}{{ request()->getBasePath() }}";
    </script>
    <script src="{{ request()->getBasePath() }}/js/dashboard.js"></script>
</body>
</html>
