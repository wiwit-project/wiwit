<?php

namespace App\Support\Exports;

use App\Enums\ExportFormat;
use LogicException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RuntimeException;

/**
 * Streams formatted export rows to a temporary CSV or XLSX file.
 */
class ExportFileWriter
{
    /**
     * @var resource|null
     */
    private $csvHandle = null;

    private ?XlsxWriter $xlsxWriter = null;

    public function __construct(
        private readonly ExportFormat $format,
        private readonly string $path,
    ) {}

    public function open(): void
    {
        match ($this->format) {
            ExportFormat::Csv => $this->openCsv(),
            ExportFormat::Xlsx => $this->openXlsx(),
        };
    }

    /**
     * @param  list<string|null>  $values
     */
    public function writeRow(array $values): void
    {
        $normalized = array_map(static fn (?string $value): string => $value ?? '', $values);

        if ($this->format === ExportFormat::Csv) {
            if (! is_resource($this->csvHandle)) {
                throw new LogicException('The CSV export file is not open.');
            }

            fputcsv($this->csvHandle, $normalized, ',', '"', '');

            return;
        }

        if ($this->xlsxWriter === null) {
            throw new LogicException('The XLSX export file is not open.');
        }

        $this->xlsxWriter->addRow(Row::fromValues($normalized));
    }

    public function close(): void
    {
        if (is_resource($this->csvHandle)) {
            fclose($this->csvHandle);
        }

        $this->csvHandle = null;

        if ($this->xlsxWriter !== null) {
            $writer = $this->xlsxWriter;
            $this->xlsxWriter = null;
            $writer->close();
        }
    }

    private function openCsv(): void
    {
        $handle = fopen($this->path, 'w');

        if ($handle === false) {
            throw new RuntimeException("Unable to open export file at [{$this->path}].");
        }

        // UTF-8 BOM so Excel opens accented characters correctly.
        fwrite($handle, "\xEF\xBB\xBF");

        $this->csvHandle = $handle;
    }

    private function openXlsx(): void
    {
        $writer = new XlsxWriter;
        $writer->openToFile($this->path);

        $this->xlsxWriter = $writer;
    }
}
