<?php

namespace App\Domain\Reporting;

use App\Domain\Support\Clock;
use App\Domain\Support\Format;
use FPDF;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/** Menulis laporan yang sama ke PDF, XLSX, dan CSV. */
final class ReportExporter
{
    private const COLUMNS = [
        'period_label' => ['Periode', 34], 'clinic' => ['Poli', 42], 'issued' => ['Tiket terbit', 21],
        'completed' => ['Selesai', 21], 'skipped' => ['Dilewati', 21], 'expired' => ['Hangus*', 21],
        'cancelled' => ['Dibatalkan', 23], 'day_closed' => ['Layanan berakhir', 30], 'open' => ['Belum selesai', 26],
        'avg_wait_minutes' => ['Rata tunggu (mnt)', 32],
    ];

    private const NOTES = [
        'Kunjungan dihitung dari tiket berstatus Selesai. *Hangus adalah bagian dari Dilewati.',
        'Rata-rata tunggu: mulai layanan dikurangi check-in pada tiket Selesai yang memiliki kedua waktu.',
    ];

    /** @return string lokasi berkas sementara */
    public function write(array $report, string $clinicLabel, string $format): string
    {
        $path = tempnam(self::folder(), 'laporan');
        match ($format) {
            'pdf' => $this->pdf($report, $clinicLabel, $path),
            default => $this->sheet($report, $clinicLabel, $path, $format),
        };

        return $path;
    }

    /** Folder milik aplikasi: folder sementara sistem belum tentu dapat ditulis oleh server web. */
    private static function folder(): string
    {
        $folder = storage_path('app/private/laporan');
        is_dir($folder) || mkdir($folder, 0700, true) || is_dir($folder);

        return $folder;
    }

    private function heading(array $report, string $clinicLabel): array
    {
        return [
            'Laporan layanan · '.config('puskesmas.name'),
            'Tanggal kunjungan: '.Format::date($report['from'], false).' sampai '.Format::date($report['to'], false).' · Poli: '.$clinicLabel,
            'Dibuat '.Format::date(Clock::local(), false).' pukul '.Clock::local()->format('H.i').' '.config('puskesmas.timezone_label'),
        ];
    }

    private function rows(array $report): array
    {
        $rows = $report['rows'];
        $rows[] = ['period_label' => 'Total', 'clinic' => ''] + $report['total'];

        return $rows;
    }

    private function sheet(array $report, string $clinicLabel, string $path, string $format): void
    {
        $writer = $format === 'xlsx' ? new XlsxWriter(new XlsxOptions(tempFolder: self::folder())) : new CsvWriter;
        $bold = $format === 'xlsx' ? (new Style)->withFontBold(true) : null;
        $writer->openToFile($path);
        if ($format === 'xlsx') {
            foreach ($this->heading($report, $clinicLabel) as $line) {
                $writer->addRow(Row::fromValues([$this->text($line)]));
            }
            $writer->addRow(Row::fromValues(['']));
        }
        $headers = [...array_column(self::COLUMNS, 0), 'Sampel tunggu', 'Tiket online', 'Pernah dilewati'];
        $writer->addRow($bold ? Row::fromValuesWithStyle($headers, $bold) : Row::fromValues($headers));
        foreach ($this->rows($report) as $row) {
            $values = array_map(fn ($key) => is_string($row[$key]) ? $this->text($row[$key]) : $row[$key], array_keys(self::COLUMNS));
            $writer->addRow(Row::fromValues([...$values, $row['wait_samples'], $row['online'], $row['ever_skipped']]));
        }
        if ($format === 'xlsx') {
            $writer->addRow(Row::fromValues(['']));
            foreach (self::NOTES as $note) {
                $writer->addRow(Row::fromValues([$note]));
            }
        }
        $writer->close();
    }

    /** Mencegah teks dibaca sebagai rumus oleh aplikasi spreadsheet. */
    private function text(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    private function pdf(array $report, string $clinicLabel, string $path): void
    {
        $enc = fn (?string $s) => iconv('UTF-8', 'windows-1252//TRANSLIT', (string) $s);
        $pdf = new class('L', 'mm', 'A4') extends FPDF
        {
            public array $columns = [];

            public function Header(): void
            {
                if ($this->PageNo() > 1) {
                    $this->tableHeader();
                }
            }

            public function tableHeader(): void
            {
                $this->SetFont('Helvetica', 'B', 9);
                $this->SetFillColor(239, 236, 228);
                foreach (array_values($this->columns) as $i => [$label, $width]) {
                    $this->Cell($width, 8, $label, 'B', 0, $i < 2 ? 'L' : 'R', true);
                }
                $this->Ln();
                $this->SetFont('Helvetica', '', 9);
            }

            public function Footer(): void
            {
                $this->SetY(-12);
                $this->SetFont('Helvetica', '', 8);
                $this->Cell(0, 6, 'Halaman '.$this->PageNo().' dari {nb}', 0, 0, 'R');
            }
        };
        $pdf->columns = self::COLUMNS;
        $pdf->AliasNbPages();
        $pdf->SetMargins(13, 12);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->SetDrawColor(213, 219, 215);
        $pdf->SetTextColor(22, 37, 31);
        $pdf->AddPage();
        foreach ($this->heading($report, $clinicLabel) as $i => $line) {
            $pdf->SetFont('Helvetica', $i === 0 ? 'B' : '', $i === 0 ? 15 : 10);
            $pdf->Cell(0, $i === 0 ? 8 : 6, $enc($line), 0, 1);
        }
        $pdf->Ln(3);
        $pdf->tableHeader();
        $rows = $this->rows($report);
        foreach ($rows as $n => $row) {
            if ($n === count($rows) - 1) {
                $pdf->SetFont('Helvetica', 'B', 9);
            }
            foreach (array_keys(self::COLUMNS) as $i => $key) {
                $value = $key === 'avg_wait_minutes'
                    ? ($row[$key] === null ? '-' : number_format($row[$key], 1, ',', '.')." (n={$row['wait_samples']})")
                    : (is_int($row[$key]) ? number_format($row[$key], 0, ',', '.') : mb_strimwidth($row[$key], 0, 26, '...'));
                $pdf->Cell(self::COLUMNS[$key][1], 7, $enc($value), 'B', 0, $i < 2 ? 'L' : 'R');
            }
            $pdf->Ln();
        }
        $pdf->Ln(3);
        $pdf->SetFont('Helvetica', '', 8);
        foreach (self::NOTES as $note) {
            $pdf->Cell(0, 5, $enc($note), 0, 1);
        }
        $pdf->Output('F', $path);
    }
}
