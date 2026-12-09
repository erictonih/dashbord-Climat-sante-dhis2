<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpError;
use App\Dhis2\Dhis2Client;

/** Renseigne les noms de district et de région des communes à partir des identifiants DHIS2 (district_ou, region_ou). */
final class HierarchySync
{
    public function run(?Dhis2Client $client = null): array
    {
        Database::ensureTechnicalTables();
        $client ??= new Dhis2Client();
        $data = $client->get('organisationUnits.json', ['filter' => 'level:in:[2,3]', 'fields' => 'id,name', 'paging' => 'false']);
        $names = [];
        foreach ($data['organisationUnits'] ?? [] as $ou) {
            if (is_string($ou['id'] ?? null) && is_string($ou['name'] ?? null)) $names[$ou['id']] = $ou['name'];
        }
        if (!$names) throw new HttpError(502, 'dhis2_invalid', 'DHIS2 n\'a renvoyé aucun district ni aucune région.');

        $pdo = Database::pdo();
        $districts = $regions = 0;
        $pdo->beginTransaction();
        try {
            $d = $pdo->prepare('UPDATE communes SET district = ? WHERE district_ou = ?');
            $r = $pdo->prepare('UPDATE communes SET region = ? WHERE region_ou = ?');
            foreach ($pdo->query('SELECT DISTINCT district_ou FROM communes WHERE district_ou IS NOT NULL')->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                if (isset($names[$id])) { $d->execute([$names[$id], $id]); $districts += $d->rowCount(); }
            }
            foreach ($pdo->query('SELECT DISTINCT region_ou FROM communes WHERE region_ou IS NOT NULL')->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                if (isset($names[$id])) { $r->execute([$names[$id], $id]); $regions += $r->rowCount(); }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['communes_avec_district' => $districts, 'communes_avec_region' => $regions, 'unites_lues' => count($names)];
    }
}
