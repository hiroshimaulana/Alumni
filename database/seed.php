<?php
/**
 * Database Seed CLI Runner (Idempotent)
 * Istanbul University MIS Alumni Portal
 *
 * Usage:
 *   php database/seed.php           (Idempotent upsert of test accounts & domain fixtures)
 *   php database/seed.php --fresh   (Reset stores to clean baseline, then seed)
 *   composer seed                   (Composer script alias)
 */

require_once __DIR__ . '/seeders/AdminSeeder.php';
require_once __DIR__ . '/seeders/UserSeeder.php';
require_once __DIR__ . '/seeders/JobPostingSeeder.php';

$fresh = in_array('--fresh', array_slice($argv ?? [], 1), true);

echo "========================================================\n";
echo "  Istanbul University MIS Portal - Database Seeder      \n";
echo "========================================================\n\n";

if ($fresh) {
    echo "[MODE] Running --fresh reset before seeding...\n";
    User::reset();
}

$adminSeeder = new AdminSeeder();
$adminResult = $adminSeeder->run();

$userSeeder = new UserSeeder();
$userResult = $userSeeder->run();

$jobSeeder = new JobPostingSeeder();
$jobResult = $jobSeeder->run($fresh);

echo "[SUCCESS] Pre-approved test accounts seeded idempotently "
   . "(created={$userResult['created']}, updated={$userResult['updated']}):\n";

foreach ($userResult['accounts'] as $entry) {
    $u = $entry['user'];
    $grad = $u['graduationYear'] !== null ? (string)$u['graduationYear'] : '—';
    echo sprintf(
        "  - [%-7s] %-14s | %-20s | role=%-7s | status=%-8s | sid=%-12s | dept=%s (grad=%s)\n",
        strtoupper($entry['action']),
        $u['name'],
        $u['email'],
        $u['role'],
        $u['status'],
        $u['studentId'] ?? '—',
        $u['department'] ?? '—',
        $grad
    );
}

echo "\n[SUMMARY]\n";
echo "  - Env Default Admin : {$adminResult['admin']['email']} ({$adminResult['admin']['role']} / {$adminResult['admin']['status']})\n";
echo "  - Total Users       : " . User::count() . "\n";
echo "  - Total Job Postings: {$jobResult['jobs_count']}\n";
echo "  - Total Applications: {$jobResult['apps_count']}\n";
if ($adminResult['db_synced'] || $userResult['db_synced'] > 0 || $jobResult['db_jobs'] > 0) {
    echo "  - Live MySQL Sync   : {$userResult['db_synced']} test users, {$jobResult['db_jobs']} jobs, {$jobResult['db_apps']} applications\n";
} else {
    echo "  - Local Persistence : database/storage/*.json updated and ready for login.\n";
}

echo "\n[OK] Database seeding finished successfully.\n";
