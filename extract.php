<?php
$data = json_decode(file_get_contents('scripts/resultado.json'), true);
file_put_contents('scripts/resultado.html', $data['html']);
echo "HTML extracted to scripts/resultado.html";
