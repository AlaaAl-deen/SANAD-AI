<?php

namespace App\Modules\MedicationAdherence\Console\Commands;

use App\Modules\MedicationAdherence\Application\DoseOccurrenceManager;
use Illuminate\Console\Command;

final class ProcessMedicationAdherence extends Command
{
    protected $signature = 'medication-adherence:process';

    protected $description = 'Generate medication doses and process adherence reminders';

    public function handle(DoseOccurrenceManager $manager): int
    {
        $manager->generate();
        $manager->process();

        return self::SUCCESS;
    }
}
