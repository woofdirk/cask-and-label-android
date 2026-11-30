<?php

namespace App\Commands;

use App\Libraries\Bottles;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Nightly, from the host's crontab (next to the core's `webweaver:cleanup`): bottles of deleted accounts that nobody
 * uses any more go with their photos. Normally that already happens right after the last tasting or holder goes;
 * this catches the rest (a tasting moved to another bottle, a pass that died halfway).
 */
class Cleanup extends BaseCommand
{
    protected $group       = 'Cask & Label';
    protected $name        = 'cask:cleanup';
    protected $description = 'Removes bottles of deleted accounts that nobody tastes or holds any more, with their photos.';

    public function run(array $params)
    {
        $ids = array_column(db_connect()->query(
            'SELECT b.id FROM bottles b WHERE b.created_by IS NULL AND b.status = ?
               AND NOT EXISTS (SELECT 1 FROM tastings t WHERE t.bottle_id = b.id)
               AND NOT EXISTS (SELECT 1 FROM bottle_holders h WHERE h.bottle_id = b.id)',
            ['pending'],
        )->getResultArray(), 'id');
        $removed = 0;
        foreach ($ids as $id) {
            $removed += Bottles::removeIfOrphaned($id) ? 1 : 0;
        }
        CLI::write("cask:cleanup: {$removed} unused bottle(s) removed.");

        return EXIT_SUCCESS;
    }
}
