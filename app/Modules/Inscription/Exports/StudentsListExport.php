<?php

namespace App\Modules\Inscription\Exports;

use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export Excel de la liste des étudiants inscrits avec filtres.
 */
class StudentsListExport implements FromArray, WithColumnWidths, WithStyles, WithTitle
{
    private int $headerRow;
    private int $lastRow;

    public function __construct(
        private array $students,
        private array $meta // annee, filiere, classe
    ) {}

    public function title(): string
    {
        return 'Liste des étudiants';
    }

    public function array(): array
    {
        $rows = [
            ["EPAC - ECOLE POLYTECHNIQUE D'ABOMEY-CALAVI - CENTRE AUTONOME DE PERFECTIONNEMENT"],
            ["Universite d'Abomey-Calavi - 01 BP 2009 COTONOU"],
            [''],
            ['Annee academique : ' . ($this->meta['annee'] ?? 'N/A')],
            ['LISTE DES ETUDIANTS'],
            [''],
            ['Filiere : ' . ($this->meta['filiere'] ?? 'N/A'), '', '', '', '', 'Niveau : ' . ($this->meta['classe'] ?? 'N/A')],
            [''],
        ];

        $this->headerRow = count($rows) + 1;
        $rows[] = ['N°', 'Matricule', 'Noms et Prenoms', 'Sexe', 'Date naiss.', 'Lieu naiss.', 'Email', 'Telephone', 'Statut'];

        foreach ($this->students as $index => $student) {
            $rows[] = [
                $index + 1,
                $student->matricule ?? 'N/A',
                $student->nomPrenoms ?? '',
                $student->sexe ?? '',
                $student->dateNaissance ? Carbon::parse($student->dateNaissance)->format('d/m/Y') : '',
                $student->lieuNaissance ?? '',
                $student->email ?? '',
                $student->telephone ?? '',
                $student->redoublant === 'Oui' ? 'Redoublant' : 'Nouveau',
            ];
        }

        $this->lastRow = count($rows);
        $rows[] = [''];
        $rows[] = ['Total : ' . count($this->students) . ' etudiant(s)', '', '', '', '', '', '', '', 'Imprime le ' . now()->format('d/m/Y a H:i')];

        return $rows;
    }

    public function columnWidths(): array
    {
        return [
            'A' => 6,
            'B' => 16,
            'C' => 36,
            'D' => 10,
            'E' => 14,
            'F' => 24,
            'G' => 30,
            'H' => 16,
            'I' => 14,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->mergeCells('A1:I1');
        $sheet->mergeCells('A2:I2');
        $sheet->mergeCells('A4:I4');
        $sheet->mergeCells('A5:I5');
        $sheet->freezePane('A' . ($this->headerRow + 1));

        $sheet->getStyle('A1:I1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => '1a3c5e']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getStyle('A5:I5')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getStyle("A{$this->headerRow}:I{$this->headerRow}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1a3c5e']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ]);

        if ($this->lastRow > $this->headerRow) {
            $dataRange = 'A' . ($this->headerRow + 1) . ':I' . $this->lastRow;
            $sheet->getStyle($dataRange)->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CCCCCC']]],
            ]);
            // Lignes alternées
            for ($r = $this->headerRow + 1; $r <= $this->lastRow; $r++) {
                if ($r % 2 === 0) {
                    $sheet->getStyle("A{$r}:I{$r}")->applyFromArray([
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'f0f4ff']],
                    ]);
                }
            }
        }

        $sheet->getPageSetup()->setOrientation('landscape');
        $sheet->getPageSetup()->setFitToWidth(1);
        $sheet->getPageSetup()->setFitToPage(true);

        return [];
    }
}
