// =======================================================================
// SMART WATERING - CUSTOM LOCAL HTTP API SKETCH (Arduino IDE Compatible)
// Open this folder "1" in your Arduino IDE to edit and upload to ESP32.
// =======================================================================

#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <ArduinoJson.h> // Ensure you have the ArduinoJson library installed
#include "soc/soc.h"
#include "soc/rtc_cntl_reg.h"

// WiFi Credentials
const char* ssid     = "Kuroserk";
const char* password = "kak@2025";

// Custom Laravel API Server URL (Pinggy Tunnel URL for local php artisan serve - HTTPS)
const char* server_url = "https://rjqdv-103-216-49-138.run.pinggy-free.link/api/device/sync";

// Pin definitions (Updated as per user's wiring setup)
const int SOIL_MOISTURE_PIN = 34;  // Analog input
const int RAIN_SENSOR_PIN   = 25;  // Digital input
const int WATER_LEVEL_PIN   = 27;  // Digital input (Water level sensor)
const int PUMP_RELAY_PIN    = 26;  // Digital output (Pump relay)

// Relay logic (Active LOW - relay turns ON when pin is LOW)
const int PUMP_ON            = LOW;
const int PUMP_OFF           = HIGH;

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
  
  // Connect to WiFi network
  WiFi.setAutoReconnect(true);
  WiFi.begin(ssid, password);

  Serial.print("Connecting to WiFi");
  int attempts = 0;
  while (WiFi.status() != WL_CONNECTED && attempts < 30) {
    delay(500);
    Serial.print(".");
    attempts++;
  }

  if (WiFi.status() != WL_CONNECTED) {
    Serial.println("\nFailed to connect to WiFi. Restarting ESP32...");
    delay(3000);
    ESP.restart();
  } else {
    Serial.println("\nWiFi Connected successfully!");
    Serial.print("ESP32 IP Address: ");
    Serial.println(WiFi.localIP());
  }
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
  
  // Water Level Sensor (Standard float switch: reads LOW when water is present/floating, HIGH when empty/dry)
  // Read the pin 10 times over 50ms to filter out mechanical contact bounce, water ripples, and electrical noise.
  int waterLowCount = 0;
  for (int i = 0; i < 10; i++) {
    if (digitalRead(WATER_LEVEL_PIN) == LOW) {
      waterLowCount++;
    }
    delay(5);
  }
  // Consider empty if at least 8 out of 10 samples are HIGH (i.e. LOW samples are <= 2)
  bool tankEmpty = (waterLowCount <= 2);
  int waterRaw = digitalRead(WATER_LEVEL_PIN); // True raw pin state for debugging
  
  // Sync state with local Laravel Server on time interval
  unsigned long now = millis();
  if (now - lastSyncUpdate >= SYNC_INTERVAL) {
    lastSyncUpdate = now;
    
    if (WiFi.status() == WL_CONNECTED) {
      WiFiClient client;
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
      waterRaw == LOW ? "LOW" : "HIGH",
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
