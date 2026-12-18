# 05 — Embedded Integration Guide (ESP32)

This guide defines the complete HTTP protocol between the ESP32 controller and the Dose Nest API. An embedded developer can implement the firmware using this document alone.

---

## 1. Network & Base Configuration

- **Connectivity:** 2.4 GHz Wi-Fi (STA mode). Reconnect automatically with exponential backoff if Wi-Fi drops.
- **Protocol:** HTTP/1.1 (local development) or **HTTPS (TLS)** in production (`WiFiClientSecure`).
- **Base URL:** `http://<server-ip>:8000` (local) or `https://api.example.com` (production).
- **Required Headers on ALL requests:**
  ```text
  X-API-KEY: <DEVICE_API_KEY>
  Content-Type: application/json
  Accept: application/json
  ```

---

## 2. Polling & Heartbeat Intervals

| Task | Endpoint | Recommended Interval |
| :--- | :--- | :--- |
| Poll next command | `GET /api/device/commands/next` | Every **5 seconds** |
| Send heartbeat | `POST /api/device/heartbeat` | Every **20–30 seconds** |
| Report box statuses | `POST /api/device/boxes/status` | On boot, after any box state change, and every **60 seconds** |

---

## 3. Command Polling Format & Responses

### Request
```http
GET /api/device/commands/next HTTP/1.1
Host: <server>
X-API-KEY: <DEVICE_API_KEY>
Accept: application/json
```

### Response When Command Is Pending (`200 OK`)
```json
{
  "success": true,
  "message": "Pending command retrieved",
  "data": {
    "command_id": 15,
    "box_id": 2,
    "box_number": 2,
    "action": "OPEN",
    "led": "GREEN",
    "attempts": 1,
    "created_at": "2026-12-18T12:00:05Z"
  }
}
```

### Response When Queue Is Empty (`200 OK`)
```json
{
  "success": true,
  "message": "No pending commands available",
  "data": {
    "command": null
  }
}
```

### Strict Command Whitelist (Hardware Safety)
- Only execute `action == "OPEN"` for `box_number` strictly in `{1, 2, 3}`.
- Ignore/reject any unknown `action` or out-of-range `box_number` and report `status: "failed"` to `/complete`.

---

## 4. LED and Lock Behavior

1. **Before execution:** Box lock is `LOCKED`, LED is `OFF`.
2. **On receiving `action: "OPEN"` for `box_number` (`1..3`):**
   - Set LED for `box_number` to `GREEN` (or matching `led` field: `OFF`, `GREEN`, `RED`, `YELLOW`, `BLUE`).
   - Actuate the compartment lock/solenoid for `box_number` conservatively (single bounded pulse; do not hold solenoid energized continuously if thermal limits apply).
3. **On unlock failure (e.g., jam/sensor error if equipped):**
   - Set LED to `RED`, report `status: "failed"` with `error_message`.
4. **After compartment closes / resets (if physical closure sensor exists):**
   - Report updated `LOCKED` / `OFF` state via `POST /api/device/boxes/status`.

---

## 5. Idempotency, Retries & Disconnection Handling

### Why Duplicate Delivery Can Happen
If the server marks a command `sent` and transmits the JSON response, but Wi-Fi drops before the ESP32 receives it (or before the ESP32's `POST /complete` reaches the server), the server holds the command for **`COMMAND_RETRY_TIMEOUT_SECONDS` (default 15s)** and then re-delivers the **exact same `command_id`** with `attempts: 2`.

### Mandatory Firmware Deduplication Rule
Keep a ring buffer (or `lastExecutedCommandId`) in RAM (and optionally NVS/EEPROM across deep sleep, though in-memory + conservative startup check works for continuous power):
- When receiving `command_id`:
  - **If `command_id` was already executed by hardware:** Do **NOT** actuate the lock again! Simply re-send `POST /api/device/commands/{command_id}/complete` with `status: "executed"`.
  - **If `command_id` is new:** Actuate the lock once, record `command_id` as executed, and immediately `POST /api/device/commands/{command_id}/complete`.
- If `POST /complete` fails due to a transient HTTP/Wi-Fi error, retry `POST /complete` up to 3 times with short backoff (e.g., 1s, 2s, 4s). The server handles duplicate `/complete` requests idempotently (`200 OK`).

---

## 6. Command Acknowledgment (`POST /api/device/commands/{id}/complete`)

### Success Payload
```json
{
  "status": "executed",
  "box_id": 2
}
```
*(Optional `executed_at` ISO-8601 string if ESP32 syncs NTP time, e.g. `"2026-12-18T12:00:08Z"`. If omitted, the server records the current UTC timestamp.)*

### Failure Payload
```json
{
  "status": "failed",
  "box_id": 2,
  "error_message": "Unable to unlock box"
}
```

---

## 7. Heartbeat & Box Status Reporting

### Heartbeat (`POST /api/device/heartbeat`)
```json
{
  "firmware_version": "1.0.0",
  "uptime_seconds": 3600
}
```
Expected `200 OK`:
```json
{
  "success": true,
  "message": "Heartbeat recorded successfully",
  "data": {
    "is_online": true,
    "last_seen_at": "2026-12-18T12:00:10Z",
    "firmware_version": "1.0.0",
    "uptime_seconds": 3600,
    "updated_at": "2026-12-18T12:00:10Z"
  }
}
```

### Box Status (`POST /api/device/boxes/status`)
```json
{
  "boxes": [
    { "box_number": 1, "led_status": "OFF", "lock_status": "LOCKED" },
    { "box_number": 2, "led_status": "GREEN", "lock_status": "UNLOCKED" },
    { "box_number": 3, "led_status": "OFF", "lock_status": "LOCKED" }
  ]
}
```
Allowed `led_status`: `OFF`, `GREEN`, `RED`, `YELLOW`, `BLUE`.
Allowed `lock_status`: `LOCKED`, `UNLOCKED`, `UNKNOWN`, `ERROR`.

---

## 8. Device Restart & Wi-Fi Disconnection Behavior

- **On Boot / Restart:**
  1. Initialize all 3 box locks to safe `LOCKED` (de-energized) state and LEDs to `OFF`.
  2. Connect to Wi-Fi.
  3. Send `POST /api/device/heartbeat` (`uptime_seconds: 0`).
  4. Send `POST /api/device/boxes/status` reporting the actual post-boot state of boxes 1–3.
  5. Resume 5-second command polling loop.
- **On Wi-Fi Disconnection:**
  - Do not actuate any box while offline.
  - Reconnect Wi-Fi; any due dose still within the 5-minute (`300s`) grace window will be retrieved on the next poll. Any dose older than the grace window will automatically be marked `missed` by the server and will **not** pop open unexpectedly upon reconnection.

---

## 9. Reference Arduino / ESP32 Pseudocode

```cpp
#include <WiFi.h>
#include <HTTPClient.h>
#include <ArduinoJson.h>

const char* BASE_URL = "http://192.168.1.50:8000";
const char* DEVICE_KEY = "YOUR_DEVICE_API_KEY";
const char* FW_VERSION = "1.0.0";

long lastExecutedCommandId = -1;
unsigned long lastPollMs = 0;
unsigned long lastHeartbeatMs = 0;

void sendHeartbeat() {
  HTTPClient http;
  http.begin(String(BASE_URL) + "/api/device/heartbeat");
  http.addHeader("X-API-KEY", DEVICE_KEY);
  http.addHeader("Content-Type", "application/json");
  http.setTimeout(5000);

  String body = "{\"firmware_version\":\"" + String(FW_VERSION) + "\",\"uptime_seconds\":" + String(millis() / 1000) + "}";
  http.POST(body);
  http.end();
}

bool acknowledgeCommand(long cmdId, int boxId, bool ok, const char* errMsg = nullptr) {
  HTTPClient http;
  http.begin(String(BASE_URL) + "/api/device/commands/" + String(cmdId) + "/complete");
  http.addHeader("X-API-KEY", DEVICE_KEY);
  http.addHeader("Content-Type", "application/json");
  http.setTimeout(5000);

  StaticJsonDocument<256> doc;
  doc["status"] = ok ? "executed" : "failed";
  doc["box_id"] = boxId;
  if (!ok && errMsg != nullptr) {
    doc["error_message"] = errMsg;
  }

  String body;
  serializeJson(doc, body);
  int code = http.POST(body);
  http.end();
  return (code >= 200 && code < 300);
}

void pollNextCommand() {
  HTTPClient http;
  http.begin(String(BASE_URL) + "/api/device/commands/next");
  http.addHeader("X-API-KEY", DEVICE_KEY);
  http.setTimeout(5000);

  int code = http.GET();
  if (code != 200) {
    http.end();
    return;
  }

  String payload = http.getString();
  http.end();

  StaticJsonDocument<512> doc;
  if (deserializeJson(doc, payload) != DeserializationError::Ok) return;
  if (!doc["success"]) return;

  JsonObject data = doc["data"];
  if (!data.containsKey("command_id")) return; // data.command == null

  long cmdId = data["command_id"];
  int boxNumber = data["box_number"];
  const char* action = data["action"];

  if (boxNumber < 1 || boxNumber > 3 || strcmp(action, "OPEN") != 0) {
    acknowledgeCommand(cmdId, boxNumber, false, "Unsupported command or invalid box_number");
    return;
  }

  // Idempotent guard: never open twice for the same command_id
  if (cmdId == lastExecutedCommandId) {
    acknowledgeCommand(cmdId, boxNumber, true);
    return;
  }

  bool unlocked = hardwareOpenBoxAndSetGreenLed(boxNumber);
  if (unlocked) {
    lastExecutedCommandId = cmdId;
    for (int i = 0; i < 3; i++) {
      if (acknowledgeCommand(cmdId, boxNumber, true)) break;
      delay(1000 * (i + 1));
    }
  } else {
    hardwareSetRedLed(boxNumber);
    acknowledgeCommand(cmdId, boxNumber, false, "Unable to unlock box");
  }
}

void loop() {
  if (WiFi.status() != WL_CONNECTED) {
    reconnectWiFi();
    return;
  }

  unsigned long now = millis();
  if (now - lastHeartbeatMs >= 25000) {
    lastHeartbeatMs = now;
    sendHeartbeat();
  }
  if (now - lastPollMs >= 5000) {
    lastPollMs = now;
    pollNextCommand();
  }
}
```
