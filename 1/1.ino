// =======================================================================
// SMART WATERING - CUSTOM LOCAL HTTP API SKETCH (Arduino IDE Compatible)
// Open this folder "1" in your Arduino IDE to edit and upload to ESP32.
// =======================================================================

#include <WiFi.h>
#include <WiFiClient.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <WiFiManager.h> // https://github.com/tzapu/WiFiManager
#include <ArduinoJson.h> // Ensure you have the ArduinoJson library installed
#include "soc/soc.h"
#include "soc/rtc_cntl_reg.h"

// WiFi credentials are now managed dynamically using WiFiManager captive portal

// Custom Laravel API Server URL
// Replace 192.168.1.100 with the actual IP address of your computer!
// Both your computer and ESP32 must be on the same local WiFi network.
const char* server_url = "http://192.168.1.131/watering/public/api/device/sync"; 

// Telegram Credentials
const char* TELEGRAM_BOT_TOKEN = "8997402336:AAG_eBIndLODOou-CXGA4PoSK2a6elu4yYA";
const char* TELEGRAM_CHAT_ID = "1764526975";

// Pin definitions
const int SOIL_MOISTURE_PIN = 32;  // Analog input
const int RAIN_SENSOR_PIN   = 33;  // Digital input
const int WATER_LEVEL_PIN   = 12;  // Digital input (Water level sensor)
const int PUMP_RELAY_PIN    = 26;  // Digital output (Pump relay)

// Relay logic (Active High)
const int PUMP_ON            = HIGH;
const int PUMP_OFF           = LOW;

// Alert Tracking State Variables
bool rainAlertSent = false;
bool tankEmptyAlertSent = false;
bool soilWetAlertSent = false;

// Manual/Auto State Variables
String manual_override = "AUTO"; // "AUTO", "ON", "OFF" (synced from local Laravel database)

// Sync / Polling Timing
unsigned long lastSyncUpdate = 0;
const unsigned long SYNC_INTERVAL = 3000; // Synchronize with Laravel every 3 seconds

// Sends alerts directly to Telegram bot
void sendTelegramAlert(String message) {
  if (WiFi.status() == WL_CONNECTED) {
    WiFiClientSecure client;
    client.setInsecure();
    HTTPClient http;
    
    message.replace(" ", "%20");
    message.replace("!", "%21");
    String url = String("https://api.telegram.org/bot") + TELEGRAM_BOT_TOKEN + "/sendMessage?chat_id=" + TELEGRAM_CHAT_ID + "&text=" + message;
    
    http.begin(client, url);
    int httpCode = http.GET();
    if (httpCode > 0) {
      Serial.println("[Telegram] Alert sent successfully!");
    } else {
      Serial.printf("[Telegram] Failed to send alert. Error: %s\n", http.errorToString(httpCode).c_str());
    }
    http.end();
  }
}

void setup() {
  WRITE_PERI_REG(RTC_CNTL_BROWN_OUT_REG, 0); // Disable brownout detector
  Serial.begin(115200);
  delay(1000);
  
  // Set relay pin and turn pump OFF immediately
  pinMode(PUMP_RELAY_PIN, OUTPUT);
  digitalWrite(PUMP_RELAY_PIN, PUMP_OFF);
  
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
  
  // WiFiManager local initialization.
  WiFiManager wm;
  
  // Set configuration portal timeout to 3 minutes (180 seconds)
  // so the ESP32 doesn't block indefinitely if power cycled during a power outage.
  wm.setConfigPortalTimeout(180);

  Serial.println("Starting WiFiManager connection process...");
  
  // Automatically connect using saved credentials,
  // or start an Access Point named "SmartWateringAP"
  if (!wm.autoConnect("SmartWateringAP")) {
    Serial.println("Failed to connect to WiFi and config portal timed out. Restarting...");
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
  
  // Water Level Sensor (Active Low: 0 = empty, 1 = OK)
  int waterRaw = digitalRead(WATER_LEVEL_PIN);
  bool tankEmpty = (waterRaw == LOW);
  
  // Send Telegram alerts on sensor transition events (One-shot triggers)
  // [Note: Offloaded to Laravel Server to prevent duplicate alerts and ESP32 SSL brownouts]
  /*
  if (isRaining && !rainAlertSent) {
    sendTelegramAlert("Now it's raining.");
    rainAlertSent = true;
  } else if (!isRaining && rainAlertSent) {
    sendTelegramAlert("Rain stopped.");
    rainAlertSent = false;
  }
  
  if (tankEmpty && !tankEmptyAlertSent) {
    sendTelegramAlert("The water Tank is Empty, please refille it.");
    tankEmptyAlertSent = true;
  } else if (!tankEmpty && tankEmptyAlertSent) {
    sendTelegramAlert("Tank refilled.");
    tankEmptyAlertSent = false;
  }
  
  if (moisture <= 2500 && !soilWetAlertSent) {
    sendTelegramAlert("This place it wet");
    soilWetAlertSent = true;
  } else if (moisture > 2500 && soilWetAlertSent) {
    sendTelegramAlert("Soil dried out.");
    soilWetAlertSent = false;
  }
  */
  
  // Sync state with local Laravel Server on time interval
  unsigned long now = millis();
  if (now - lastSyncUpdate >= SYNC_INTERVAL) {
    lastSyncUpdate = now;
    
    if (WiFi.status() == WL_CONNECTED) {
      WiFiClient client;
      HTTPClient http;
      
      http.begin(client, server_url);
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
      Serial.println("[Sync] WiFi disconnected. Waiting for auto-reconnection...");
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

  if (tankEmpty) {
    // Safety lock: always turn pump OFF if tank is empty
    shouldPumpBeOn = false;
  } 
  else {
    if (manual_override == "AUTO") {
      shouldPumpBeOn = (moisture > 2500); // ON if soil is dry (above 2500)
    } 
    else if (manual_override == "ON") {
      shouldPumpBeOn = true;
    } 
    else {
      shouldPumpBeOn = false;
    }
  }

  int currentPumpState = digitalRead(PUMP_RELAY_PIN);
  int targetPumpState = shouldPumpBeOn ? PUMP_ON : PUMP_OFF;
  
  if (currentPumpState != targetPumpState) {
    digitalWrite(PUMP_RELAY_PIN, targetPumpState);
    // [Note: Offloaded pump change alerts to Laravel Server for full context (website / schedule / tank empty reasons)]
  }
  
  delay(10); // Yield to system threads
}
