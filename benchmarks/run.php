<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use KaririCode\ORM\Core\Bulk\BulkOperator;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use OrmBench\Record;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/Record.php';

[$script, $engine, $task] = $argv;
$schema = 'CREATE TABLE records (id INTEGER PRIMARY KEY, title VARCHAR(128) NOT NULL, quantity INTEGER NOT NULL)';
$insert = 'INSERT INTO records (id,title,quantity) VALUES (?,?,?)';
$select = 'SELECT id,title,quantity FROM records';
$seed = "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<10000)
         INSERT INTO records SELECT i, 'item-' || i, i*3 FROM n";
$write = $task === 'flush';
$pdo = null;
if ($engine === 'doctrine') {
    $config = ORMSetup::createAttributeMetadataConfig([__DIR__], true);
    $config->enableNativeLazyObjects(true);
    $dbal = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
    $em = new EntityManager($dbal, $config);
    $em->getClassMetadata(Record::class);
    $pdo = $dbal->getNativeConnection();
    $readAll = static fn() => $em->getRepository(Record::class)->findAll();
    $cycle = static function (int $id) use ($em): int {
        $q = $em->find(Record::class, $id)->quantity;
        $em->clear();
        return $q;
    };
    $flush = static function (array $rows) use ($em): void {
        foreach ($rows as $row) {
            $em->persist($row);
        }
        $em->flush();
    };
} elseif ($engine === 'pdo') {
    $pdo = new PDO('sqlite::memory:');
    $readAll = static function () use ($pdo, $select): array {
        $records = [];
        foreach ($pdo->query($select, PDO::FETCH_NUM) as $row) {
            $records[] = new Record(...$row);
        }
        return $records;
    };
    $cycle = static function (int $id) use ($pdo, $select): int {
        $statement = $pdo->prepare($select . ' WHERE id = ?');
        $statement->execute([$id]);
        return (new Record(...$statement->fetch(PDO::FETCH_NUM)))->quantity;
    };
    $flush = static function (array $rows) use ($pdo, $insert): void {
        $pdo->beginTransaction();
        $statement = $pdo->prepare($insert);
        foreach ($rows as $row) {
            $statement->execute([$row->id, $row->title, $row->quantity]);
        }
        $pdo->commit();
    };
} elseif (in_array($engine, ['kariri', 'bulk'], true)) {
    $db = Databases::sqlite();
    $session = SessionFactory::create($db);
    $repo = $session->getRepository(Record::class);
    $readAll = static fn() => $repo->findAll();
    $cycle = static function (int $id) use ($session): int {
        $q = $session->getRepository(Record::class)->get($id)->quantity;
        $session->resetForRequest();
        return $q;
    };
    $metadata = new MetadataRegistry(new AttributeReader());
    $metadata->warmUp([Record::class]);
    $bulk = new BulkOperator($db, $metadata, new ReadonlyHydrator(new TypeRegistry()));
    $flush = static function (array $rows) use ($session, $engine, $bulk): void {
        if ($engine === 'bulk') {
            $bulk->insertBatches($rows, 100);
            return;
        }
        foreach ($rows as $row) {
            $session->persist($row);
        }
        $session->flush();
    };
} else {
    throw new InvalidArgumentException('Unknown engine');
}

$execute = $pdo ? $pdo->exec(...) : $db->execute(...);
$execute($schema);
if ($write) {
    $rows = array_map(static fn(int $i) => new Record($i, 'item-' . $i, $i * 3), range(1, 1000));
} else {
    $execute($seed);
    for ($i = 1; $i <= 100; ++$i) {
        $cycle($i);
    }
}
gc_collect_cycles();
memory_reset_peak_usage();
$samples = $task === 'worker' ? array_fill(0, 10, 0) : [];
$base = memory_get_usage();
$start = hrtime(true);
if ($write) {
    $flush($rows);
} elseif ($task === 'hydrate') {
    $rows = $readAll();
} elseif ($task === 'worker') {
    $total = 0;
    for ($i = 1; $i <= 10000; ++$i) {
        $total += $cycle($i);
        if ($i % 1000 === 0) {
            gc_collect_cycles();
            $samples[intdiv($i, 1000) - 1] = memory_get_usage() - $base;
        }
    }
} else {
    throw new InvalidArgumentException('Unknown task');
}
$ms = (hrtime(true) - $start) / 1e6;
$peak = memory_get_peak_usage() - $base;
$delta = memory_get_usage() - $base;
if ($write) {
    $sql = 'SELECT COUNT(*) AS n, SUM(quantity) AS q FROM records';
    $check = $pdo ? $pdo->query($sql)->fetch(PDO::FETCH_ASSOC) : $db->fetchOne($sql);
    $ok = (int)$check['n'] === 1000 && (int)$check['q'] === 1501500;
} elseif ($task === 'hydrate') {
    $ok = count($rows) === 10000 && array_sum(array_column($rows, 'quantity')) === 150015000;
} else {
    $ok = $total === 150015000;
}
if (!$ok) {
    throw new RuntimeException('Checksum mismatch');
}
echo json_encode(compact('engine','task','ms','peak','delta','samples'), JSON_THROW_ON_ERROR), PHP_EOL;
