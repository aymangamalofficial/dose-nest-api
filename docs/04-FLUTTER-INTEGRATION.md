# 04 — Flutter Integration Guide

## 1. Authentication & Firebase Boundary

> [!IMPORTANT]
> **Firebase Authentication is managed completely inside the Flutter application and is NOT part of this PHP API.**
> This API does not verify Firebase ID tokens, manage user accounts, or support multi-user/multi-device tenants.

To communicate with the Dose Nest API, Flutter sends the single application key in the `X-API-KEY` header:

```text
X-API-KEY: <APP_API_KEY>
Content-Type: application/json
Accept: application/json
```

---

## 2. Configuration

Store the base URL and `APP_API_KEY` via `--dart-define` (never hardcode production keys in public source control):

```dart
class ApiConfig {
  static const String baseUrl = String.fromEnvironment(
    'DOSE_NEST_BASE_URL',
    defaultValue: 'http://10.0.2.2:8000', // Android emulator -> host localhost
  );

  static const String appApiKey = String.fromEnvironment(
    'DOSE_NEST_APP_KEY',
    defaultValue: 'change-me-flutter-app-api-key',
  );

  static const Duration requestTimeout = Duration(seconds: 10);
}
```

> **Networking Tip:** On Android Emulator use `http://10.0.2.2:8000`. On a physical phone over local Wi-Fi use your PC's LAN IP (e.g., `http://192.168.1.50:8000`). In production, always use `https://`.

---

## 3. HTTP Client, Error Handling, Timeouts & Retries

Using the `http` package (`http: ^1.2.0` in `pubspec.yaml`):

```dart
import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'package:http/http.dart' as http;

class ApiException implements Exception {
  final int statusCode;
  final String message;
  final Map<String, List<String>> errors;

  ApiException(this.statusCode, this.message, [this.errors = const {}]);

  @override
  String toString() => 'ApiException($statusCode): $message';
}

class DoseNestClient {
  final http.Client _client;

  DoseNestClient({http.Client? client}) : _client = client ?? http.Client();

  Map<String, String> get _headers => const {
        'X-API-KEY': ApiConfig.appApiKey,
        'Content-Type': 'application/json',
        'Accept': 'application/json',
      };

  Future<dynamic> request(
    String method,
    String path, {
    Map<String, String>? queryParameters,
    Map<String, dynamic>? body,
    int maxRetries = 2,
  }) async {
    final uri = Uri.parse('${ApiConfig.baseUrl}$path').replace(
      queryParameters: queryParameters,
    );

    int attempt = 0;
    while (true) {
      attempt++;
      try {
        late http.Response res;
        final encoded = body != null ? jsonEncode(body) : null;

        switch (method.toUpperCase()) {
          case 'GET':
            res = await _client.get(uri, headers: _headers).timeout(ApiConfig.requestTimeout);
            break;
          case 'POST':
            res = await _client.post(uri, headers: _headers, body: encoded).timeout(ApiConfig.requestTimeout);
            break;
          case 'PUT':
            res = await _client.put(uri, headers: _headers, body: encoded).timeout(ApiConfig.requestTimeout);
            break;
          case 'DELETE':
            res = await _client.delete(uri, headers: _headers).timeout(ApiConfig.requestTimeout);
            break;
          default:
            throw ArgumentError('Unsupported HTTP method: $method');
        }

        final decoded = jsonDecode(res.body) as Map<String, dynamic>;
        if (res.statusCode >= 200 && res.statusCode < 300 && decoded['success'] == true) {
          return decoded['data'];
        }

        final rawErrors = decoded['errors'];
        final parsedErrors = <String, List<String>>{};
        if (rawErrors is Map<String, dynamic>) {
          rawErrors.forEach((k, v) {
            if (v is List) {
              parsedErrors[k] = v.map((e) => e.toString()).toList();
            }
          });
        }

        throw ApiException(
          res.statusCode,
          decoded['message']?.toString() ?? 'Request failed',
          parsedErrors,
        );
      } on TimeoutException {
        if (method.toUpperCase() == 'GET' && attempt <= maxRetries) {
          await Future.delayed(Duration(milliseconds: 400 * attempt));
          continue;
        }
        throw ApiException(408, 'Request timed out. Check Wi-Fi connection.');
      } on SocketException {
        if (method.toUpperCase() == 'GET' && attempt <= maxRetries) {
          await Future.delayed(Duration(milliseconds: 400 * attempt));
          continue;
        }
        throw ApiException(503, 'Unable to reach Dose Nest server.');
      }
    }
  }
}
```

**Retry Rule:** Only automatically retry idempotent `GET` requests on transient network/timeout failures. Never blindly retry `POST` on unknown errors without checking if it succeeded, and handle `409 Conflict` / `422 Validation failed` by displaying `message` and `errors` directly in the UI.

---

## 4. Dart Models

```dart
class ActiveAssignmentSummary {
  final int id;
  final int medicationId;
  final String medicationName;
  final String medicationDosage;
  final int quantity;
  final String startDate;
  final String? endDate;

  ActiveAssignmentSummary({
    required this.id,
    required this.medicationId,
    required this.medicationName,
    required this.medicationDosage,
    required this.quantity,
    required this.startDate,
    this.endDate,
  });

  factory ActiveAssignmentSummary.fromJson(Map<String, dynamic> json) => ActiveAssignmentSummary(
        id: json['id'] as int,
        medicationId: json['medication_id'] as int,
        medicationName: json['medication_name'] as String,
        medicationDosage: json['medication_dosage'] as String,
        quantity: json['quantity'] as int,
        startDate: json['start_date'] as String,
        endDate: json['end_date'] as String?,
      );
}

class MedicineBox {
  final int id;
  final int boxNumber;
  final String status; // idle | due | open | error
  final String ledStatus; // OFF | GREEN | RED | YELLOW | BLUE
  final String lockStatus; // LOCKED | UNLOCKED | UNKNOWN | ERROR
  final ActiveAssignmentSummary? activeAssignment;

  MedicineBox({
    required this.id,
    required this.boxNumber,
    required this.status,
    required this.ledStatus,
    required this.lockStatus,
    this.activeAssignment,
  });

  factory MedicineBox.fromJson(Map<String, dynamic> json) => MedicineBox(
        id: json['id'] as int,
        boxNumber: json['box_number'] as int,
        status: json['status'] as String,
        ledStatus: json['led_status'] as String,
        lockStatus: json['lock_status'] as String,
        activeAssignment: json['active_assignment'] != null
            ? ActiveAssignmentSummary.fromJson(json['active_assignment'] as Map<String, dynamic>)
            : null,
      );
}

class DeviceStatus {
  final bool isOnline;
  final String? lastSeenAt;
  final String? firmwareVersion;
  final int? uptimeSeconds;

  DeviceStatus({
    required this.isOnline,
    this.lastSeenAt,
    this.firmwareVersion,
    this.uptimeSeconds,
  });

  factory DeviceStatus.fromJson(Map<String, dynamic> json) => DeviceStatus(
        isOnline: json['is_online'] as bool,
        lastSeenAt: json['last_seen_at'] as String?,
        firmwareVersion: json['firmware_version'] as String?,
        uptimeSeconds: json['uptime_seconds'] as int?,
      );
}

class Medication {
  final int id;
  final String name;
  final String dosage;
  final String? description;

  Medication({required this.id, required this.name, required this.dosage, this.description});

  factory Medication.fromJson(Map<String, dynamic> json) => Medication(
        id: json['id'] as int,
        name: json['name'] as String,
        dosage: json['dosage'] as String,
        description: json['description'] as String?,
      );
}

class MedicationSchedule {
  final int id;
  final int assignmentId;
  final int boxNumber;
  final String medicationName;
  final String medicationDosage;
  final String scheduledTime; // "HH:MM" in Africa/Cairo
  final List<int> daysOfWeek; // 1=Mon .. 7=Sun
  final bool isActive;

  MedicationSchedule({
    required this.id,
    required this.assignmentId,
    required this.boxNumber,
    required this.medicationName,
    required this.medicationDosage,
    required this.scheduledTime,
    required this.daysOfWeek,
    required this.isActive,
  });

  factory MedicationSchedule.fromJson(Map<String, dynamic> json) => MedicationSchedule(
        id: json['id'] as int,
        assignmentId: json['assignment_id'] as int,
        boxNumber: json['box_number'] as int,
        medicationName: json['medication_name'] as String,
        medicationDosage: json['medication_dosage'] as String,
        scheduledTime: json['scheduled_time'] as String,
        daysOfWeek: (json['days_of_week'] as List<dynamic>).map((e) => e as int).toList(),
        isActive: json['is_active'] as bool,
      );
}

class DoseLog {
  final int id;
  final int boxNumber;
  final String medicationName;
  final String medicationDosage;
  final DateTime scheduledAt;
  final DateTime? openedAt;
  final DateTime? confirmedAt;
  final String status; // pending | opened | confirmed | missed | failed
  final String? notes;

  DoseLog({
    required this.id,
    required this.boxNumber,
    required this.medicationName,
    required this.medicationDosage,
    required this.scheduledAt,
    this.openedAt,
    this.confirmedAt,
    required this.status,
    this.notes,
  });

  factory DoseLog.fromJson(Map<String, dynamic> json) => DoseLog(
        id: json['id'] as int,
        boxNumber: json['box_number'] as int,
        medicationName: json['medication_name'] as String,
        medicationDosage: json['medication_dosage'] as String,
        scheduledAt: DateTime.parse(json['scheduled_at'] as String).toLocal(),
        openedAt: json['opened_at'] != null ? DateTime.parse(json['opened_at'] as String).toLocal() : null,
        confirmedAt: json['confirmed_at'] != null ? DateTime.parse(json['confirmed_at'] as String).toLocal() : null,
        status: json['status'] as String,
        notes: json['notes'] as String?,
      );
}
```

---

## 5. CRUD & UI Integration Examples

### Displaying Box Statuses & Device Online Badge
```dart
Future<({List<MedicineBox> boxes, DeviceStatus device})> fetchBoxes(DoseNestClient api) async {
  final data = await api.request('GET', '/api/boxes') as Map<String, dynamic>;
  final boxes = (data['boxes'] as List<dynamic>)
      .map((e) => MedicineBox.fromJson(e as Map<String, dynamic>))
      .toList();
  final device = DeviceStatus.fromJson(data['device_status'] as Map<String, dynamic>);
  return (boxes: boxes, device: device);
}
```

- Show a green `"ESP32 Online"` badge when `device.isOnline == true`, or amber `"Offline"` when `false`.
- Render a 3-card grid for `boxNumber` 1, 2, 3 showing `lockStatus`, `ledStatus` indicator color, and `activeAssignment?.medicationName ?? 'Empty'`.

### Creating a Medication, Assigning to Box 2, and Adding a Schedule
```dart
// 1. Create medication
final medData = await api.request('POST', '/api/medications', body: {
  'name': 'Metformin',
  'dosage': '500mg',
  'description': 'Take after dinner',
}) as Map<String, dynamic>;

// 2. Assign to Box 2
final assignData = await api.request('POST', '/api/assignments', body: {
  'medication_id': medData['id'],
  'box_id': 2,
  'quantity': 30,
  'start_date': '2026-12-18',
  'end_date': '2027-01-17',
}) as Map<String, dynamic>;

// 3. Create daily schedule at 20:00 Cairo time
await api.request('POST', '/api/schedules', body: {
  'assignment_id': assignData['id'],
  'scheduled_time': '20:00',
  'days_of_week': [1, 2, 3, 4, 5, 6, 7],
  'is_active': true,
});
```

### Displaying Dose Logs & Confirming Intake
```dart
Future<List<DoseLog>> fetchDoseLogs(DoseNestClient api, {String? dateYmd, String? status}) async {
  final query = <String, String>{};
  if (dateYmd != null) query['date'] = dateYmd;
  if (status != null) query['status'] = status;

  final data = await api.request('GET', '/api/dose-logs', queryParameters: query) as Map<String, dynamic>;
  return (data['dose_logs'] as List<dynamic>)
      .map((e) => DoseLog.fromJson(e as Map<String, dynamic>))
      .toList();
}

Future<void> confirmDoseTaken(DoseNestClient api, int doseLogId) async {
  await api.request('POST', '/api/dose-logs/$doseLogId/confirm', body: {
    'notes': 'Confirmed by user in app',
  });
}
```

### Loading & Empty States Best Practices
- **Loading:** Show a skeleton or `CircularProgressIndicator` while `FutureBuilder` / `AsyncNotifier` is fetching.
- **Empty State:**
  - `medications.isEmpty`: Show `"No medications added yet"` with a `"Add Medication"` CTA.
  - `schedules.isEmpty`: Show `"No active schedules configured"`.
  - `doseLogs.isEmpty`: Show `"No dose history for the selected filters"`.
- **Conflict (`409`):** When assigning a second active medicine to an already occupied box, surface `e.message` (e.g., `"Box #2 already has an overlapping active medication assignment"`) in a `SnackBar` or dialog.
- **Intake Prompt:** Highlight `status == 'opened'` dose logs with a `"Confirm Taken"` button so the patient confirms consumption separately from hardware unlocking.
