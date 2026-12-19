<?php
declare(strict_types=1);
$owner = new PDO(getenv('LAB_DSN'), 'kc', getenv('LAB_OWNER_PASSWORD') ?: '');
foreach ([
    'DROP TABLE IF EXISTS runtime_rows, orm_outbox',
    'CREATE TABLE runtime_rows (tenant_id VARCHAR(12), id INTEGER, marker VARCHAR(80) NOT NULL, PRIMARY KEY(tenant_id,id))',
    "INSERT INTO runtime_rows VALUES ('a',1,'a:1'), ('b',1,'b:1')",
    'ALTER TABLE runtime_rows ENABLE ROW LEVEL SECURITY',
    "CREATE POLICY runtime_rows_tenant ON runtime_rows USING (tenant_id = current_setting('app.current_tenant',true)) WITH CHECK (tenant_id = current_setting('app.current_tenant',true))",
    'CREATE TABLE orm_outbox (event_id VARCHAR(100) PRIMARY KEY,event_type VARCHAR(80) NOT NULL,payload JSONB NOT NULL,occurred_at VARCHAR(40) NOT NULL)',
    'GRANT SELECT, INSERT, UPDATE, DELETE ON runtime_rows, orm_outbox TO kc_app',
] as $sql) {
    $owner->exec($sql);
}
