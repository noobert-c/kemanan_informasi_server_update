<?php
require_once __DIR__ . "/../../database/db.php";

header("Content-Type: application/javascript; charset=UTF-8");
header("Cache-Control: no-store");

$cfg = [
    "apiKey" => appEnv("FIREBASE_API_KEY"),
    "authDomain" => appEnv("FIREBASE_AUTH_DOMAIN"),
    "projectId" => appEnv("FIREBASE_PROJECT_ID"),
    "storageBucket" => appEnv("FIREBASE_STORAGE_BUCKET"),
    "messagingSenderId" => appEnv("FIREBASE_MESSAGING_SENDER_ID"),
    "appId" => appEnv("FIREBASE_APP_ID"),
    "measurementId" => appEnv("FIREBASE_MEASUREMENT_ID"),
];

echo "export const firebaseRuntimeConfig = " . json_encode($cfg, JSON_UNESCAPED_SLASHES) . ";\n";
