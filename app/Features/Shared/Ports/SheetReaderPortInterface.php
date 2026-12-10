<?php
declare(strict_types=1);

namespace App\Features\Shared\Ports;

use App\Features\Shared\SheetSyncException;

/** Lectura de una hoja externa (Google Sheets) como matriz de filas. */
interface SheetReaderPortInterface {

    /**
     * Valores crudos del rango A1 (majorDimension ROWS, sin formatear).
     *
     * @return list<list<mixed>>
     * @throws SheetSyncException si falta configuracion o falla la API
     */
    public function readValues(string $range): array;
}
