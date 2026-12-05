<?php
declare(strict_types=1);

function corporateScheduleBlocksTable(PDO $pdo): void {
    static $ready=false;
    if($ready)return;
    $exists=$pdo->query("SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='corporate_schedule_blocks'");
    if($exists->fetchColumn()){$ready=true;return;}
    // Midnight represents a full day. Other timestamps represent individual slots.
    $pdo->exec('CREATE TABLE IF NOT EXISTS corporate_schedule_blocks (
        campaign_id BIGINT UNSIGNED NOT NULL,
        teacher_id BIGINT UNSIGNED NOT NULL,
        starts_at DATETIME NOT NULL,
        PRIMARY KEY(campaign_id,teacher_id,starts_at),
        FOREIGN KEY(campaign_id) REFERENCES corporate_campaigns(id),
        FOREIGN KEY(teacher_id) REFERENCES teachers(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ready=true;
}

function corporateSlotIsBlocked(string $startsAt,array $blocks): bool {
    return isset($blocks[$startsAt])||isset($blocks[substr($startsAt,0,10).' 00:00:00']);
}

function corporateScheduleBlocks(PDO $pdo,int $campaignId,int $teacherId): array {
    $q=$pdo->prepare('SELECT starts_at FROM corporate_schedule_blocks
        WHERE campaign_id=? AND teacher_id=? AND starts_at>=CURRENT_DATE');
    $q->execute([$campaignId,$teacherId]);
    return array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
}
