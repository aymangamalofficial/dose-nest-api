-- Dose Nest SQLite Schema
-- Requires PRAGMA foreign_keys = ON on every connection.

CREATE TABLE IF NOT EXISTS boxes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    box_number INTEGER NOT NULL UNIQUE CHECK (box_number IN (1, 2, 3)),
    status TEXT NOT NULL DEFAULT 'idle' CHECK (status IN ('idle', 'due', 'open', 'error')),
    led_status TEXT NOT NULL DEFAULT 'OFF' CHECK (led_status IN ('OFF', 'GREEN', 'RED', 'YELLOW', 'BLUE')),
    lock_status TEXT NOT NULL DEFAULT 'LOCKED' CHECK (lock_status IN ('LOCKED', 'UNLOCKED', 'UNKNOWN', 'ERROR')),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS medications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    dosage TEXT NOT NULL,
    description TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS medication_assignments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    medication_id INTEGER NOT NULL,
    box_id INTEGER NOT NULL,
    quantity INTEGER NOT NULL DEFAULT 1 CHECK (quantity >= 0),
    start_date TEXT NOT NULL,
    end_date TEXT NULL CHECK (end_date IS NULL OR end_date >= start_date),
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (medication_id) REFERENCES medications(id) ON DELETE RESTRICT,
    FOREIGN KEY (box_id) REFERENCES boxes(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS medication_schedules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    assignment_id INTEGER NOT NULL,
    scheduled_time TEXT NOT NULL,
    days_of_week TEXT NOT NULL DEFAULT '1,2,3,4,5,6,7',
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (assignment_id) REFERENCES medication_assignments(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS dose_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    schedule_id INTEGER NULL,
    box_id INTEGER NOT NULL,
    medication_id INTEGER NOT NULL,
    scheduled_at TEXT NOT NULL,
    opened_at TEXT NULL,
    confirmed_at TEXT NULL,
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'opened', 'confirmed', 'missed', 'failed')),
    notes TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (schedule_id, scheduled_at),
    FOREIGN KEY (schedule_id) REFERENCES medication_schedules(id) ON DELETE SET NULL,
    FOREIGN KEY (box_id) REFERENCES boxes(id) ON DELETE RESTRICT,
    FOREIGN KEY (medication_id) REFERENCES medications(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS device_commands (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    schedule_id INTEGER NULL,
    dose_log_id INTEGER NULL,
    box_id INTEGER NOT NULL,
    command_type TEXT NOT NULL CHECK (command_type IN ('OPEN_BOX')),
    payload TEXT NOT NULL,
    occurrence_key TEXT NULL UNIQUE,
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'sent', 'executed', 'failed')),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    created_at TEXT NOT NULL,
    sent_at TEXT NULL,
    executed_at TEXT NULL,
    error_message TEXT NULL,
    FOREIGN KEY (schedule_id) REFERENCES medication_schedules(id) ON DELETE SET NULL,
    FOREIGN KEY (dose_log_id) REFERENCES dose_logs(id) ON DELETE SET NULL,
    FOREIGN KEY (box_id) REFERENCES boxes(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS device_status (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    is_online INTEGER NOT NULL DEFAULT 0 CHECK (is_online IN (0, 1)),
    last_seen_at TEXT NULL,
    firmware_version TEXT NULL,
    uptime_seconds INTEGER NULL CHECK (uptime_seconds IS NULL OR uptime_seconds >= 0),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_assignments_box_active
    ON medication_assignments(box_id, is_active);

CREATE INDEX IF NOT EXISTS idx_assignments_medication
    ON medication_assignments(medication_id);

CREATE INDEX IF NOT EXISTS idx_schedules_assignment_active
    ON medication_schedules(assignment_id, is_active);

CREATE INDEX IF NOT EXISTS idx_dose_logs_scheduled_at
    ON dose_logs(scheduled_at);

CREATE INDEX IF NOT EXISTS idx_dose_logs_status
    ON dose_logs(status);

CREATE INDEX IF NOT EXISTS idx_dose_logs_box_id
    ON dose_logs(box_id);

CREATE INDEX IF NOT EXISTS idx_dose_logs_medication_id
    ON dose_logs(medication_id);

CREATE INDEX IF NOT EXISTS idx_commands_status_id
    ON device_commands(status, id);
