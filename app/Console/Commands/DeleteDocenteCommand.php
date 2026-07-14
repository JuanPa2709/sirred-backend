<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Docente;

class DeleteDocenteCommand extends Command
{
    protected $signature = 'docente:delete-latest';
    
    public function handle()
    {
        $d = Docente::latest()->first();
        if ($d) {
            if (method_exists($d, 'facturacions')) {
                $d->facturacions()->delete();
            }
            if (method_exists($d, 'facturas')) {
                $d->facturas()->delete();
            }
            // Add other relations if necessary. But wait, we can just use DB facade
            \DB::table('facturacions')->where('docente_id', $d->id)->delete();
            $d->delete();
            $this->info("Deleted docente ID: " . $d->id);
        } else {
            $this->info("No docente found.");
        }
    }
}
