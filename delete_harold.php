<?php
require 'vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$docentes = App\Models\Docente::where('nombre', 'like', '%harold%')->get();
foreach($docentes as $d){
    App\Models\Facturacion::where('docente_id', $d->id)->delete();
    $d->delete();
    echo 'Deleted ' . $d->nombre . PHP_EOL;
}
echo "Done.\n";
