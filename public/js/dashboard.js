document.addEventListener('DOMContentLoaded', () => {
    // DOM Elements
    const connStatus = document.getElementById('connection-status');
    const refreshBtn = document.getElementById('refresh-btn');
    const tankWarningBanner = document.getElementById('tank-warning-banner');
    
    // Moisture elements
    const moistureGaugeFill = document.getElementById('moisture-gauge-fill');
    const moisturePercentage = document.getElementById('moisture-percentage');
    const moistureLabel = document.getElementById('moisture-label');
    const moistureRaw = document.getElementById('moisture-raw');
    
    // Weather elements
    const weatherIconContainer = document.getElementById('weather-icon-container');
    const rainStatusText = document.getElementById('rain-status-text');
    const rainRawPin = document.getElementById('rain-raw-pin');
    
    // Tank elements
    const tankWaterFill = document.getElementById('tank-water-fill');
    const tankStatusBadge = document.getElementById('tank-status-badge');
    const tankPercentText = document.getElementById('tank-percent-text');
    const tankRawPin = document.getElementById('tank-raw-pin');
    
    // Pump elements
    const pumpSpinner = document.getElementById('pump-spinner');
    const pumpStatusBadge = document.getElementById('pump-status-badge');
    const pumpStatusNote = document.getElementById('pump-status-note');
    
    // Controls
    const autoModeToggle = document.getElementById('auto-mode-toggle');
    const manualPumpToggle = document.getElementById('manual-pump-toggle');
    const manualControlRow = document.getElementById('manual-control-row');
    const manualPumpHelp = document.getElementById('manual-pump-help');
    
    // Scheduler elements
    const addScheduleForm = document.getElementById('add-schedule-form');
    const scheduleTimeInput = document.getElementById('schedule-time');
    const scheduleDurationInput = document.getElementById('schedule-duration');
    const schedulesList = document.getElementById('schedules-list');
    
    // Logs
    const logList = document.getElementById('log-list');
    const clearLogBtn = document.getElementById('clear-log-btn');

    // System States & Chart Instance
    let isPolling = false;
    let pollInterval = null;
    let previousState = null;
    let moistureChart = null;

    // CSRF Setup for Axios/Fetch
    const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

    // Initializations
    loadLogs();
    initChart();
    loadHistoryData();
    loadSchedules();

    // Fetch initial status and start interval
    updateDashboard(true);
    pollInterval = setInterval(() => {
        updateDashboard(false);
    }, 3000);

    // Event Listeners
    refreshBtn.addEventListener('click', () => {
        if (isPolling) return;
        refreshBtn.classList.add('spinning');
        
        // Refresh everything
        Promise.all([
            updateDashboard(true),
            loadHistoryData(),
            loadSchedules()
        ]).finally(() => {
            setTimeout(() => {
                refreshBtn.classList.remove('spinning');
            }, 500);
        });
    });

    autoModeToggle.addEventListener('change', async (e) => {
        const isChecked = e.target.checked;
        const targetValue = isChecked ? 1 : 0;
        
        autoModeToggle.disabled = true;
        addLog(`Sending command: Switch Auto Mode ${isChecked ? 'ON' : 'OFF'}...`, 'control');
        
        const success = await sendControlCommand('V1', targetValue);
        if (success) {
            addLog(`Auto Mode successfully set to ${isChecked ? 'AUTOMATIC' : 'MANUAL'}.`, 'control');
            updateDashboard(true);
        } else {
            addLog(`Failed to change Auto Mode.`, 'alert');
            autoModeToggle.checked = !isChecked; // Revert
        }
        autoModeToggle.disabled = false;
    });

    if (manualPumpToggle) {
        manualPumpToggle.addEventListener('change', async (e) => {
            const isChecked = e.target.checked;
            const targetValue = isChecked ? 1 : 0;
            
            manualPumpToggle.disabled = true;
            addLog(`Sending command: Turn Pump ${isChecked ? 'ON' : 'OFF'}...`, 'control');
            
            const success = await sendControlCommand('V0', targetValue);
            if (success) {
                addLog(`Manual command: Pump turned ${isChecked ? 'ON' : 'OFF'}.`, 'control');
                updateDashboard(true);
            } else {
                addLog(`Failed to update pump state.`, 'alert');
                manualPumpToggle.checked = !isChecked; // Revert
            }
            manualPumpToggle.disabled = false;
        });
    }

    clearLogBtn.addEventListener('click', () => {
        localStorage.removeItem('aquaflow_logs');
        logList.innerHTML = '';
        addLog('System log cleared.', 'system');
    });

    // Scheduler Form Submission
    addScheduleForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const startTime = scheduleTimeInput.value;
        const duration = parseInt(scheduleDurationInput.value);

        if (!startTime || !duration) return;

        addLog(`Creating schedule for ${startTime} (${duration} mins)...`, 'control');

        try {
            const response = await fetch(`${APP_URL}/api/schedules`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({ start_time: startTime, duration: duration })
            });
            const data = await response.json();

            if (data.success) {
                addLog(`Schedule added successfully: Start ${startTime} for ${duration} mins.`, 'control');
                addScheduleForm.reset();
                loadSchedules();
            } else {
                addLog(`Failed to add schedule: ${data.error || 'Server error'}`, 'alert');
            }
        } catch (error) {
            console.error('Error adding schedule:', error);
            addLog('Network error adding schedule.', 'alert');
        }
    });

    // Core Dashboard Functions
    async function updateDashboard(isManualRefresh = false) {
        if (isPolling && !isManualRefresh) return;
        isPolling = true;

        try {
            const response = await fetch(`${APP_URL}/api/status`);
            const data = await response.json();

            if (data.success) {
                // Update Connection Badge
                if (data.hardwareConnected) {
                    connStatus.className = 'status-badge online';
                    connStatus.querySelector('.status-text').textContent = 'ESP32 Connected';
                } else {
                    connStatus.className = 'status-badge offline';
                    connStatus.querySelector('.status-text').textContent = 'ESP32 Offline';
                }

                // Get pin values
                const v = data.values;
                
                // Trigger event logs for state changes
                detectStateChanges(v);

                // 1. Update Soil Moisture Gauge
                // Calibration for standard analog/capacitive soil moisture sensor:
                // Dry in Air: high ADC reading (~3200 to 4095) -> 0% moisture (DRY)
                // Wet in Water: low ADC reading (~1000 to 1500) -> 100% moisture (WET)
                const moistureVal = v.v2;
                const dryVal = 4095; // Air / Dry threshold (0%)
                const wetVal = 1000; // Water / Wet threshold (100%)
                let pct = Math.round(((dryVal - moistureVal) / (dryVal - wetVal)) * 100);
                pct = Math.max(0, Math.min(100, pct)); // clamp 0-100

                moisturePercentage.textContent = `${pct}%`;
                moistureRaw.textContent = moistureVal;
                
                const offset = 314 - (pct / 100) * 314;
                moistureGaugeFill.style.strokeDashoffset = offset;

                if (moistureVal > 2500) {
                    moistureLabel.textContent = 'DRY';
                    moistureLabel.style.color = 'var(--accent-amber)';
                    moistureGaugeFill.style.stroke = 'var(--accent-amber)';
                } else if (moistureVal > 1500) {
                    moistureLabel.textContent = 'MOIST';
                    moistureLabel.style.color = 'var(--accent-blue)';
                    moistureGaugeFill.style.stroke = 'var(--accent-blue)';
                } else {
                    moistureLabel.textContent = 'WET';
                    moistureLabel.style.color = 'var(--accent-green)';
                    moistureGaugeFill.style.stroke = 'var(--accent-green)';
                }

                // 2. Update Weather Status (Rain)
                const isRaining = (v.v3 === 1);
                rainRawPin.textContent = isRaining ? 'LOW (Wet)' : 'HIGH (Dry)';
                if (isRaining) {
                    weatherIconContainer.className = 'weather-icon rain-animation';
                    weatherIconContainer.innerHTML = '<i class="fa-solid fa-cloud-showers-water"></i>';
                    rainStatusText.textContent = 'Raining';
                    rainStatusText.style.color = 'var(--accent-blue)';
                } else {
                    weatherIconContainer.className = 'weather-icon sun-glowing';
                    weatherIconContainer.innerHTML = '<i class="fa-solid fa-sun"></i>';
                    rainStatusText.textContent = 'No Rain';
                    rainStatusText.style.color = 'var(--accent-amber)';
                }

                // 3. Update Water Supply (Tank Level)
                const isTankEmpty = (v.v4 === 1);
                tankRawPin.textContent = isTankEmpty ? 'LOW (Empty)' : 'HIGH (OK)';
                if (isTankEmpty) {
                    tankWarningBanner.classList.remove('hidden');
                    tankWaterFill.style.height = '5%';
                    tankWaterFill.classList.add('empty');
                    tankStatusBadge.className = 'badge empty';
                    tankStatusBadge.textContent = 'EMPTY';
                    tankPercentText.textContent = '0% (Empty)';
                } else {
                    tankWarningBanner.classList.add('hidden');
                    tankWaterFill.style.height = '100%';
                    tankWaterFill.classList.remove('empty');
                    tankStatusBadge.className = 'badge ok';
                    tankStatusBadge.textContent = 'OK';
                    tankPercentText.textContent = '100% Full';
                }

                // 4. Update Water Pump Status
                const isPumpOn = (v.v5 === 'ON');
                if (isPumpOn) {
                    pumpSpinner.classList.add('spinning');
                    pumpStatusBadge.className = 'badge-status on';
                    pumpStatusBadge.textContent = 'ON';
                    pumpStatusNote.innerHTML = 'Active Watering: <strong style="color:var(--accent-green)">ON</strong>';
                } else {
                    pumpSpinner.classList.remove('spinning');
                    pumpStatusBadge.className = 'badge-status off';
                    pumpStatusBadge.textContent = 'OFF';
                    pumpStatusNote.innerHTML = 'Active Watering: <strong>OFF</strong>';
                }

                // 5. Update Control Toggles
                const isAutoMode = (v.v1 === 1);
                if (autoModeToggle) autoModeToggle.checked = isAutoMode;
                if (manualPumpToggle) {
                    manualPumpToggle.checked = isPumpOn;

                    if (isAutoMode) {
                        manualPumpToggle.disabled = true;
                        if (manualControlRow) manualControlRow.classList.add('disabled');
                        if (manualPumpHelp) manualPumpHelp.textContent = 'Override inactive. Pump managed automatically by sensors & schedules.';
                    } else {
                        if (isTankEmpty) {
                            manualPumpToggle.disabled = true;
                            if (manualControlRow) manualControlRow.classList.add('disabled');
                            if (manualPumpHelp) manualPumpHelp.textContent = 'Pump disabled: Safety lock active (Water tank empty).';
                        } else {
                            manualPumpToggle.disabled = false;
                            if (manualControlRow) manualControlRow.classList.remove('disabled');
                            if (manualPumpHelp) manualPumpHelp.textContent = 'Manually toggle water pump ON/OFF.';
                        }
                    }
                }

                // Dynamic live addition of data to chart
                if (moistureChart && isPolling === false) {
                    const nowStr = new Date(data.timestamp).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
                    
                    // Only add if timestamp is different from last element
                    const labels = moistureChart.data.labels;
                    if (labels.length === 0 || labels[labels.length - 1] !== nowStr) {
                        labels.push(nowStr);
                        moistureChart.data.datasets[0].data.push(pct);
                        moistureChart.data.datasets[1].data.push(isPumpOn ? 100 : 0);

                        // Keep max 30 points on live scroll, or reload history data
                        if (labels.length > 30) {
                            labels.shift();
                            moistureChart.data.datasets[0].data.shift();
                            moistureChart.data.datasets[1].data.shift();
                        }
                        moistureChart.update('none'); // silent update
                    }
                }

                // Save current state as previous
                previousState = { ...v };

            } else {
                handleOfflineState(data.error || 'Server returned invalid response');
            }
        } catch (error) {
            handleOfflineState(error.message);
        } finally {
            isPolling = false;
        }
    }

    async function sendControlCommand(pin, value) {
        try {
            const response = await fetch(`${APP_URL}/api/control`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({ pin, value })
            });
            const data = await response.json();
            
            // Reload history to instantly capture control transitions in the chart
            if (data.success) {
                setTimeout(loadHistoryData, 1000);
            }
            return data.success;
        } catch (error) {
            console.error('API update error:', error);
            return false;
        }
    }

    function handleOfflineState(errorMsg) {
        connStatus.className = 'status-badge offline';
        connStatus.querySelector('.status-text').textContent = 'Dashboard Server Error';
        console.error('Dashboard Error:', errorMsg);
    }

    // Schedules Management API CRUD
    async function loadSchedules() {
        try {
            const response = await fetch(`${APP_URL}/api/schedules`);
            const resData = await response.json();

            if (resData.success) {
                renderSchedules(resData.data);
            }
        } catch (error) {
            console.error('Error fetching schedules:', error);
        }
    }

    function renderSchedules(schedules) {
        schedulesList.innerHTML = '';

        if (schedules.length === 0) {
            schedulesList.innerHTML = '<li class="schedule-empty-msg">No active watering schedules.</li>';
            return;
        }

        schedules.forEach(sched => {
            const li = document.createElement('li');
            li.className = 'schedule-item';
            li.innerHTML = `
                <div class="schedule-info">
                    <i class="fa-solid fa-clock-rotate-left schedule-icon"></i>
                    <span class="schedule-time-display">${sched.start_time}</span>
                    <span class="schedule-duration-display">${sched.duration} mins</span>
                </div>
                <div class="schedule-actions">
                    <label class="switch" style="width:40px; height:22px;">
                        <input type="checkbox" class="schedule-toggle-checkbox" data-id="${sched.id}" ${sched.is_active ? 'checked' : ''}>
                        <span class="slider round" style="border-radius:34px; before:width:14px; before:height:14px; before:left:3px; before:bottom:3px;"></span>
                    </label>
                    <button class="delete-btn delete-schedule-btn" data-id="${sched.id}" title="Delete Schedule">
                        <i class="fa-regular fa-trash-can"></i>
                    </button>
                </div>
            `;

            // Adjust switch styles for smaller toggle in schedule
            const checkboxSlider = li.querySelector('.slider');
            const customStyles = document.createElement('style');
            customStyles.textContent = `
                .schedule-item .switch input:checked + .slider:before {
                    transform: translateX(18px) !important;
                }
            `;
            document.head.appendChild(customStyles);

            // Bind toggle switch change
            li.querySelector('.schedule-toggle-checkbox').addEventListener('change', async (e) => {
                const id = e.target.getAttribute('data-id');
                const isChecked = e.target.checked;
                
                e.target.disabled = true;
                addLog(`Toggling schedule active state...`, 'control');
                
                try {
                    const response = await fetch(`${APP_URL}/api/schedules/${id}/toggle`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        }
                    });
                    const data = await response.json();
                    if (data.success) {
                        addLog(`Schedule ${sched.start_time} set to ${isChecked ? 'ACTIVE' : 'INACTIVE'}.`, 'control');
                    } else {
                        addLog('Failed to toggle schedule.', 'alert');
                        e.target.checked = !isChecked; // Revert
                    }
                } catch (error) {
                    console.error('Error toggling schedule:', error);
                    e.target.checked = !isChecked; // Revert
                } finally {
                    e.target.disabled = false;
                }
            });

            // Bind delete button click
            li.querySelector('.delete-schedule-btn').addEventListener('click', async (e) => {
                const id = sched.id;
                if (!confirm(`Are you sure you want to delete the schedule at ${sched.start_time}?`)) return;

                addLog(`Deleting schedule ${sched.start_time}...`, 'control');

                try {
                    const response = await fetch(`${APP_URL}/api/schedules/${id}`, {
                        method: 'DELETE',
                        headers: {
                            'X-CSRF-TOKEN': csrfToken
                        }
                    });
                    const data = await response.json();
                    if (data.success) {
                        addLog(`Schedule deleted successfully.`, 'control');
                        loadSchedules();
                    } else {
                        addLog(`Failed to delete schedule.`, 'alert');
                    }
                } catch (error) {
                    console.error('Error deleting schedule:', error);
                    addLog('Network error deleting schedule.', 'alert');
                }
            });

            schedulesList.appendChild(li);
        });
    }

    // Chart.js Historical Render
    function initChart() {
        const ctx = document.getElementById('moisture-history-chart').getContext('2d');
        
        // Create gradients
        const moistureGradient = ctx.createLinearGradient(0, 0, 0, 250);
        moistureGradient.addColorStop(0, 'rgba(56, 189, 248, 0.45)');
        moistureGradient.addColorStop(1, 'rgba(56, 189, 248, 0.0)');

        const pumpGradient = ctx.createLinearGradient(0, 0, 0, 250);
        pumpGradient.addColorStop(0, 'rgba(74, 222, 128, 0.18)');
        pumpGradient.addColorStop(1, 'rgba(74, 222, 128, 0.0)');

        moistureChart = new Chart(ctx, {
            type: 'line',
            data: {
                labels: [],
                datasets: [
                    {
                        label: 'Soil Moisture %',
                        data: [],
                        borderColor: '#38bdf8',
                        borderWidth: 2,
                        backgroundColor: moistureGradient,
                        fill: true,
                        tension: 0.4,
                        yAxisID: 'y'
                    },
                    {
                        label: 'Watering Active (Pump)',
                        data: [],
                        borderColor: '#4ade80',
                        borderWidth: 1.5,
                        backgroundColor: pumpGradient,
                        fill: true,
                        stepped: 'before',
                        tension: 0,
                        yAxisID: 'y_pump',
                        pointRadius: 0
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        display: false // We use our own customized header legend
                    },
                    tooltip: {
                        mode: 'index',
                        intersect: false,
                        backgroundColor: 'rgba(15, 23, 42, 0.95)',
                        titleColor: '#94a3b8',
                        bodyColor: '#f8fafc',
                        borderColor: 'rgba(255, 255, 255, 0.1)',
                        borderWidth: 1,
                        padding: 10,
                        callbacks: {
                            label: function(context) {
                                let label = context.dataset.label || '';
                                if (context.datasetIndex === 0) {
                                    return `${label}: ${context.parsed.y}%`;
                                } else {
                                    return `${label}: ${context.parsed.y > 0 ? 'ON 💧' : 'OFF'}`;
                                }
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: {
                            color: 'rgba(255, 255, 255, 0.02)'
                        },
                        ticks: {
                            color: '#64748b',
                            font: {
                                size: 10
                            },
                            maxRotation: 0,
                            autoSkip: true,
                            maxTicksLimit: 12
                        }
                    },
                    y: {
                        position: 'left',
                        min: 0,
                        max: 100,
                        grid: {
                            color: 'rgba(255, 255, 255, 0.04)'
                        },
                        ticks: {
                            color: '#38bdf8',
                            font: {
                                size: 10
                            },
                            callback: value => `${value}%`
                        }
                    },
                    y_pump: {
                        position: 'right',
                        min: 0,
                        max: 100,
                        grid: {
                            drawOnChartArea: false // do not display double grids
                        },
                        ticks: {
                            color: '#4ade80',
                            font: {
                                size: 10
                            },
                            maxTicksLimit: 2,
                            callback: value => value > 0 ? 'ON' : 'OFF'
                        }
                    }
                }
            }
        });
    }

    async function loadHistoryData() {
        try {
            const response = await fetch(`${APP_URL}/api/history`);
            const resData = await response.json();

            if (resData.success && moistureChart) {
                const logs = resData.data;

                const labels = [];
                const moistureData = [];
                const pumpData = [];

                logs.forEach(log => {
                    const time = new Date(log.created_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                    labels.push(time);
                    
                    // Moisture mapping
                    const minWet = 1000;
                    const maxDry = 4095;
                    let pct = Math.round(((maxDry - log.moisture) / (maxDry - minWet)) * 100);
                    pct = Math.max(0, Math.min(100, pct));
                    moistureData.push(pct);

                    // Pump state mapping (ON = 100, OFF = 0)
                    pumpData.push(log.pump_state === 'ON' ? 100 : 0);
                });

                moistureChart.data.labels = labels;
                moistureChart.data.datasets[0].data = moistureData;
                moistureChart.data.datasets[1].data = pumpData;
                moistureChart.update();
            }
        } catch (error) {
            console.error('Error fetching history logs:', error);
        }
    }

    // State Change Detection & Logging
    function detectStateChanges(newState) {
        if (!previousState) {
            addLog(`Dashboard monitoring activated. Mode: ${newState.v1 === 1 ? 'AUTOMATIC' : 'MANUAL'}.`, 'system');
            if (newState.v4 === 1) addLog("Alert: Water tank is empty!", "alert");
            if (newState.v2 > 2500) addLog("Moisture Alert: Soil is dry.", "alert");
            return;
        }

        // 1. Mode Change
        if (previousState.v1 !== newState.v1) {
            const mode = (newState.v1 === 1) ? 'AUTOMATIC' : 'MANUAL';
            addLog(`System Mode: Changed to ${mode} mode.`, 'control');
        }

        // 2. Pump status change
        if (previousState.v5 !== newState.v5) {
            const pumpState = newState.v5;
            const trigger = (newState.v1 === 1) ? 'automatically (sensor or schedule trigger)' : 'by user command';
            addLog(`Watering Pump: Turned ${pumpState} ${trigger}.`, pumpState === 'ON' ? 'control' : 'system');
            
            // Reload history logs to capture transition instantly in the chart
            setTimeout(loadHistoryData, 1000);
        }

        // 3. Rain detection change
        if (previousState.v3 !== newState.v3) {
            if (newState.v3 === 1) {
                addLog('Weather Alert: Rain detected! 🌧️ System holding.', 'alert');
            } else {
                addLog('Weather Alert: Rain has stopped. ☀️', 'system');
            }
            setTimeout(loadHistoryData, 1000);
        }

        // 4. Tank empty status change
        if (previousState.v4 !== newState.v4) {
            if (newState.v4 === 1) {
                addLog('CRITICAL: Water tank empty! Pump locked out.', 'alert');
            } else {
                addLog('Supply Update: Water tank refilled. Safety lock released.', 'system');
            }
            setTimeout(loadHistoryData, 1000);
        }

        // 5. Moisture levels alerts crossing boundaries
        if (previousState.v2 <= 2500 && newState.v2 > 2500) {
            addLog('Soil Alert: Soil dried out. Watering recommended.', 'alert');
        } else if (previousState.v2 > 2500 && newState.v2 <= 2500) {
            addLog('Soil Status: Soil moisture replenished.', 'system');
        }
    }

    // Helper: Local Storage Logs
    function addLog(message, type = 'system') {
        const time = new Date().toLocaleTimeString();
        const logs = JSON.parse(localStorage.getItem('aquaflow_logs') || '[]');
        
        logs.unshift({ time, message, type });
        if (logs.length > 50) logs.pop();
        localStorage.setItem('aquaflow_logs', JSON.stringify(logs));
        renderLogs(logs);
    }

    function loadLogs() {
        const logs = JSON.parse(localStorage.getItem('aquaflow_logs') || '[]');
        if (logs.length === 0) return;
        renderLogs(logs);
    }

    function renderLogs(logs) {
        logList.innerHTML = '';
        logs.forEach(log => {
            const entry = document.createElement('div');
            entry.className = `log-entry ${log.type}`;
            entry.innerHTML = `
                <span class="log-time">${log.time}</span>
                <span class="log-msg">${log.message}</span>
            `;
            logList.appendChild(entry);
        });
    }
});
