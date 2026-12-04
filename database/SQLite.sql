-- Account schema adapted from Argora Foundry (MIT).
CREATE TABLE "users" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL CHECK ("id" >= 0),
    "email" VARCHAR(249) NOT NULL,
    "password" VARCHAR(255) NOT NULL,
    "username" VARCHAR(100) DEFAULT NULL,
    "status" INTEGER NOT NULL CHECK ("status" >= 0) DEFAULT "0",
    "verified" INTEGER NOT NULL CHECK ("verified" >= 0) DEFAULT "0",
    "resettable" INTEGER NOT NULL CHECK ("resettable" >= 0) DEFAULT "1",
    "roles_mask" INTEGER NOT NULL CHECK ("roles_mask" >= 0) DEFAULT "4",
    "registered" INTEGER NOT NULL CHECK ("registered" >= 0),
    "last_login" INTEGER CHECK ("last_login" >= 0) DEFAULT NULL,
    "force_logout" INTEGER NOT NULL CHECK ("force_logout" >= 0) DEFAULT "0",
    "tfa_secret" VARCHAR(32),
    "tfa_enabled" INTEGER DEFAULT 0,
    "auth_method" VARCHAR(10) NOT NULL DEFAULT 'password' CHECK(auth_method IN ('password','2fa','webauthn')),
    tfa_last_step BIGINT NOT NULL DEFAULT 0,
    panel_access INTEGER NOT NULL DEFAULT 0,
    CONSTRAINT "email" UNIQUE ("email")
);

CREATE TABLE "users_audit" (
    "user_id" INTEGER NOT NULL,
    "user_event" VARCHAR(255) NOT NULL,
    "user_resource" VARCHAR(255) DEFAULT NULL,
    "user_agent" VARCHAR(255) NOT NULL,
    "user_ip" VARCHAR(45) NOT NULL,
    "user_location" VARCHAR(45) DEFAULT NULL,
    "event_time" DATETIME NOT NULL,
    "user_data" TEXT DEFAULT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_users_audit_user_id ON users_audit(user_id);
CREATE INDEX IF NOT EXISTS idx_users_audit_user_event ON users_audit(user_event);
CREATE INDEX IF NOT EXISTS idx_users_audit_user_ip ON users_audit(user_ip);

CREATE TABLE "users_confirmations" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL CHECK ("id" >= 0),
    "user_id" INTEGER NOT NULL CHECK ("user_id" >= 0),
    "email" VARCHAR(249) NOT NULL,
    "selector" VARCHAR(16) NOT NULL,
    "token" VARCHAR(255) NOT NULL,
    "expires" INTEGER NOT NULL CHECK ("expires" >= 0),
    CONSTRAINT "selector" UNIQUE ("selector")
);
CREATE INDEX "users_confirmations.email_expires" ON "users_confirmations" ("email", "expires");
CREATE INDEX "users_confirmations.user_id" ON "users_confirmations" ("user_id");

CREATE TABLE "users_remembered" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL CHECK ("id" >= 0),
    "user_id" INTEGER NOT NULL CHECK ("user_id" >= 0),
    "selector" VARCHAR(24) NOT NULL,
    "token" VARCHAR(255) NOT NULL,
    "expires" INTEGER NOT NULL CHECK ("expires" >= 0),
    CONSTRAINT "selector" UNIQUE ("selector")
);
CREATE INDEX "users_remembered.user_id" ON "users_remembered" ("user_id");

CREATE TABLE "users_resets" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL CHECK ("id" >= 0),
    "user_id" INTEGER NOT NULL CHECK ("user_id" >= 0),
    "selector" VARCHAR(20) NOT NULL,
    "token" VARCHAR(255) NOT NULL,
    "expires" INTEGER NOT NULL CHECK ("expires" >= 0),
    CONSTRAINT "selector" UNIQUE ("selector")
);
CREATE INDEX "users_resets.user_expires" ON "users_resets" ("user_id", "expires");

CREATE TABLE "users_throttling" (
    "bucket" VARCHAR(44) PRIMARY KEY NOT NULL,
    "tokens" REAL NOT NULL CHECK ("tokens" >= 0),
    "replenished_at" INTEGER NOT NULL CHECK ("replenished_at" >= 0),
    "expires_at" INTEGER NOT NULL CHECK ("expires_at" >= 0)
);
CREATE INDEX "users_throttling.expires_at" ON "users_throttling" ("expires_at");

CREATE TABLE "users_webauthn" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "user_id" INTEGER NOT NULL,
    "credential_id" BLOB NOT NULL UNIQUE,
    "public_key" TEXT NOT NULL,
    "attestation_object" BLOB,
    "sign_count" INTEGER NOT NULL,
    "user_agent" VARCHAR(512),
    "created_at" DATETIME DEFAULT CURRENT_TIMESTAMP,
    "last_used_at" DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id)
);
