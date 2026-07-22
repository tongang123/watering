// =======================================================================
// SMART WATERING - CUSTOM LOCAL HTTP API SKETCH (Arduino IDE Compatible)
// Open this folder "1" in your Arduino IDE to edit and upload to ESP32.
// =======================================================================

#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <ArduinoJson.h>  // Ensure you have the ArduinoJson library installed
#include <WiFiManager.h>  // WiFiManager by tzapu (install via Library Manager)
#include "soc/soc.h"
#include "soc/rtc_cntl_reg.h"

// Custom Laravel API Server URL (Render - Production)
const char* server_url = "https://smart-watering.onrender.com/api/device/sync";

// Pin definitions (Updated as per user's wiring setup)
const int SOIL_MOISTURE_PIN = 34;  // Analog input
const int RAIN_SENSOR_PIN   = 25;  // Digital input
const int WATER_LEVEL_PIN   = 27;  // Digital input (Water level sensor)
const int PUMP_RELAY_PIN    = 26;  // Digital output (Pump relay)

// Water Level Sensor Polarity:
// LOW  = Out of water / float DOWN (Tank EMPTY - switch closed to GND or NC)
// HIGH = Submerged in water / float UP (Tank OK - switch open)
const int WATER_EMPTY_PIN_STATE = LOW;

// Relay logic (Active HIGH - relay turns ON when pin is HIGH)
const int PUMP_ON  = HIGH; // Relay Energized -> Pump ON
const int PUMP_OFF = LOW;  // Relay De-energized -> Pump OFF


// Manual/Auto State Variables
String manual_override = "AUTO"; // "AUTO", "ON", "OFF" (synced from local Laravel database)

// Sync / Polling Timing
unsigned long lastSyncUpdate = 0;
const unsigned long SYNC_INTERVAL = 3000; // Synchronize with Laravel every 3 seconds

void setup() {
  WRITE_PERI_REG(RTC_CNTL_BROWN_OUT_REG, 0); // Disable brownout detector

  // *** Set relay pin FIRST before anything else to prevent boot-time float triggering ***
  pinMode(PUMP_RELAY_PIN, OUTPUT);
  digitalWrite(PUMP_RELAY_PIN, PUMP_OFF); // Ensure pump is OFF immediately on boot

  Serial.begin(115200);
  delay(1000);
  
  // Configure input pins
  pinMode(RAIN_SENSOR_PIN, INPUT_PULLUP);
  pinMode(WATER_LEVEL_PIN, INPUT_PULLUP);
  
  Serial.println();
  Serial.println("=========================================");
  Serial.println("   SMART WATERING - CUSTOM HTTP FIRMWARE ");
  Serial.println("=========================================");
  Serial.println("Watch the output logs below to verify operations.");
  Serial.println("=========================================");
  Serial.println();
  
  // --- WiFiManager: Captive Portal for WiFi Configuration ---
  // If no saved WiFi credentials (or saved network is unreachable),
  // the ESP32 creates an Access Point named "SmartWatering-Setup".
  // Connect to it with your phone/laptop and a captive portal will
  // open automatically for you to select and enter your WiFi credentials.
  // Credentials are saved to flash and reused on subsequent boots.
  WiFiManager wm;

  // Auto-connect: tries saved credentials first, opens AP portal if that fails.
  // Timeout after 120 seconds of portal inactivity, then restart.
  wm.setConfigPortalTimeout(120);

  bool connected = wm.autoConnect("SmartWatering-Setup");

  if (!connected) {
    Serial.println("\nFailed to connect via WiFiManager. Restarting ESP32...");
    delay(3000);
    ESP.restart();
  }

  Serial.println("\nWiFi Connected successfully!");
  Serial.print("ESP32 IP Address: ");
  Serial.println(WiFi.localIP());
}

void loop() {
  // Read Sensors (Average Soil Moisture)
  long total = 0;
  for (int i = 0; i < 10; i++) {
    total += analogRead(SOIL_MOISTURE_PIN);
    delay(5);
  }
  int moisture = total / 10;
  
  // Rain Sensor (Active Low)
  int rainRaw = digitalRead(RAIN_SENSOR_PIN);
  bool isRaining = (rainRaw == LOW);
  
  // Water Level Sensor (Float switch with INPUT_PULLUP)
  // Standard float switch: Submerged in water -> Float UP -> Contact CLOSED to GND -> Pin LOW (Tank OK)
  //                       Out of water -> Float DOWN -> Contact OPEN -> Pin HIGH via pullup (Tank EMPTY)
  // Read the pin 10 times over 50ms to filter out contact bounce and noise.
  int waterEmptyCount = 0;
  for (int i = 0; i < 10; i++) {
    if (digitalRead(WATER_LEVEL_PIN) == WATER_EMPTY_PIN_STATE) {
      waterEmptyCount++;
    }
    delay(5);
  }
  // Tank is EMPTY if pin state matches WATER_EMPTY_PIN_STATE (waterEmptyCount >= 8)
  bool tankEmpty = (waterEmptyCount >= 8);
  int waterRaw = digitalRead(WATER_LEVEL_PIN); // True raw pin state for debugging
  
  // Sync state with local Laravel Server on time interval
  unsigned long now = millis();
  if (now - lastSyncUpdate >= SYNC_INTERVAL) {
    lastSyncUpdate = now;
    
    if (WiFi.status() == WL_CONNECTED) {
      WiFiClientSecure client;
      client.setInsecure(); // Skip certificate verification for HTTPS
      HTTPClient http;
      
      http.begin(client, server_url);
      http.setTimeout(3000); // 3 seconds timeout to prevent freezing the loop if the server is offline
      http.addHeader("Content-Type", "application/json");
      
      // Build JSON document (compatible with ArduinoJson 6 & 7)
      StaticJsonDocument<200> doc;
      doc["moisture"] = moisture;
      doc["is_raining"] = isRaining ? 1 : 0;
      doc["tank_empty"] = tankEmpty ? 1 : 0;
      doc["pump_state"] = (digitalRead(PUMP_RELAY_PIN) == PUMP_ON) ? "ON" : "OFF";
      
      String requestBody;
      serializeJson(doc, requestBody);
      
      Serial.print("[Sync] Sending data: ");
      Serial.println(requestBody);
      
      int httpResponseCode = http.POST(requestBody);
      
      if (httpResponseCode == HTTP_CODE_OK) {
        String responseBody = http.getString();
        Serial.print("[Sync] Server response: ");
        Serial.println(responseBody);
        
        StaticJsonDocument<200> responseDoc;
        DeserializationError error = deserializeJson(responseDoc, responseBody);
        
        if (!error && responseDoc.containsKey("manual_override")) {
          const char* targetMode = responseDoc["manual_override"];
          manual_override = String(targetMode); // Sync mode config
          Serial.printf("[Sync] Override synchronized to: %s\n", targetMode);
        } else {
          Serial.println("[Sync] Failed to parse JSON response");
        }
      } else {
        Serial.printf("[Sync] HTTP error code: %d - %s\n", httpResponseCode, http.errorToString(httpResponseCode).c_str());
      }
      
      http.end();
    } else {
      Serial.println("[Sync] WiFi disconnected. ESP32 auto-reconnecting...");
    }
    
    // Console debugging logs
    Serial.println("=========================================");
    Serial.printf("  SOIL MOISTURE : %d", moisture);
    if (moisture > 2500) {
      Serial.println("  [DRY - needs water]");
    } else if (moisture > 1500) {
      Serial.println("  [MOIST]");
    } else {
      Serial.println("  [WET]");
    }
    
    Serial.printf("  RAIN SENSOR   : pin=%s -> %s\n",
      rainRaw == LOW ? "LOW" : "HIGH",
      isRaining ? "YES, RAINING" : "NO RAIN");
    
    Serial.printf("  WATER LEVEL   : pin=%s -> Tank %s\n",
      waterRaw == LOW ? "LOW (Empty)" : "HIGH (OK)",
      tankEmpty ? "EMPTY" : "OK");
      
    Serial.printf("  PUMP MODE     : %s\n", manual_override.c_str());
    Serial.println("-----------------------------------------");
    Serial.println();
  }

  // --- Pump Control Logic ---
  bool shouldPumpBeOn = false;

  if (tankEmpty || isRaining) {
    // Safety locks: always turn pump OFF if tank is empty OR if it is raining
    shouldPumpBeOn = false;
  } 
  else {
    if (manual_override == "ON") {
      // Pump is ON if manually turned ON or if the server schedule is active (which sends "ON")
      shouldPumpBeOn = true;
    } 
    else {
      // If server sends "AUTO" or "OFF", the pump stays OFF. 
      // Soil moisture is only monitored, not used to trigger the pump.
      shouldPumpBeOn = false;
    }
  }

  int currentPumpState = digitalRead(PUMP_RELAY_PIN);
  int targetPumpState = shouldPumpBeOn ? PUMP_ON : PUMP_OFF;
  
  if (currentPumpState != targetPumpState) {
    digitalWrite(PUMP_RELAY_PIN, targetPumpState);
  }
  
  delay(10); // Yield to system threads
}
