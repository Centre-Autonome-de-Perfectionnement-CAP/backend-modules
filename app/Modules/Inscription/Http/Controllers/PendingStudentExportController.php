<?php

namespace App\Modules\Inscription\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inscription\Services\PendingStudentExportService;
use App\Modules\Inscription\Http\Requests\ExportPendingStudentsRequest;
use App\Traits\ApiResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PendingStudentExportController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected PendingStudentExportService $exportService
    ) {
        $this->middleware('auth:sanctum');
    }

    public function exportPdf(ExportPendingStudentsRequest $request)
    {
        $filters = $request->only(['year', 'filiere', 'cohort']);

        $validation = $this->exportService->validateStudentsHaveStatus($filters);
        if ($validation) {
            return $this->errorResponse($validation['message'], 422);
        }

        $data = $this->exportService->prepareExportData($filters);
        $template = $this->exportService->getTemplate($data['isPrepa']);
        $filename = $this->exportService->generateFilename('pdf', $data);

        \Log::info('Export PDF filename:', ['filename' => $filename, 'data' => $data]);

        $pdf = Pdf::loadView("core::pdfs.{$template}", $data)
            ->setPaper('a4', 'landscape');

        $output = $pdf->output();

        return response()->make($output, 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    public function exportExcel(ExportPendingStudentsRequest $request)
    {
        $filters = $request->only(['year', 'filiere', 'cohort']);

        $validation = $this->exportService->validateStudentsHaveStatus($filters);
        if ($validation) {
            return $this->errorResponse($validation['message'], 422);
        }

        $data = $this->exportService->prepareExportData($filters);
        $filename = $this->exportService->generateFilename('xlsx', $data);

        $spreadsheet = new Spreadsheet();
        $worksheet = $spreadsheet->getActiveSheet();

        if ($data['isPrepa']) {
            $worksheet->setCellValue('A1', 'Liste CUCA-CUO - ' . $data['department']);

            $row = 3;
            $worksheet->setCellValue('A' . $row, 'N° d\'ordre');
            $worksheet->setCellValue('B' . $row, 'Nom et prénoms');
            $worksheet->setCellValue('C' . $row, 'Nationalité');
            $worksheet->setCellValue('D' . $row, 'Spécialité');
            $worksheet->setCellValue('E' . $row, 'Documents');
            $worksheet->setCellValue('F' . $row, 'Avis CUCA');
            $worksheet->setCellValue('G' . $row, 'Commentaire');

            $row++;
            $i = 1;
            foreach ($data['pendingStudents'] as $student) {
                $worksheet->setCellValue('A' . $row, $i);
                $worksheet->setCellValue('B' . $row, $student->personalInformation->last_name . ' ' . $student->personalInformation->first_names);
                $worksheet->setCellValue('C' . $row, $student->personalInformation->birth_country);
                $worksheet->setCellValue('D' . $row, 'Première année en Classes Préparatoires');
                $documents = is_string($student->documents) ? json_decode($student->documents, true) : $student->documents;
                $worksheet->setCellValue('E' . $row, implode(', ', array_keys($documents ?? [])));
                $worksheet->setCellValue('F' . $row, $student->cuca_opinion === 'pending' ? 'Non défini' : $student->cuca_opinion);
                $worksheet->setCellValue('G' . $row, $student->cuca_comment ?? '');

                $row++;
                $i++;
            }
        } else {
            $worksheet->mergeCells('A1:R1');
            $worksheet->mergeCells('A2:R2');
            $worksheet->setCellValue('A1', "FICHE D'EXAMEN DES DOSSIERS CUCA_CUO");
            $worksheet->setCellValue('A2', 'ANNÉE ACADÉMIQUE ' . $data['academicYear']);

            foreach ($data['reviewColumns'] as $index => $header) {
                $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
                $worksheet->setCellValue($column . '3', $header);
            }

            $row = 4;
            foreach ($data['reviewRows'] as $reviewRow) {
                foreach (array_keys($data['reviewColumns']) as $index => $key) {
                    $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
                    $worksheet->setCellValue($column . $row, $reviewRow[$key] ?? '');
                }

                $row++;
            }

            $lastRow = max(3, $row - 1);
            $worksheet->getStyle('A1:R1')->getFont()->setBold(true)->setSize(18);
            $worksheet->getStyle('A1:R1')->getAlignment()
                ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER)
                ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER)
                ->setWrapText(true);
            $worksheet->getStyle('A2:R2')->getFont()->setBold(true)->setSize(12);
            $worksheet->getStyle('A2:R2')->getAlignment()
                ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT)
                ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
            $worksheet->getStyle('A3:R3')->getFont()->setBold(true)->setSize(8);
            $worksheet->getStyle('A3:R3')->getAlignment()
                ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER)
                ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER)
                ->setWrapText(true);
            $worksheet->getStyle('A3:R' . $lastRow)->getBorders()->getAllBorders()
                ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
            if ($lastRow >= 4) {
                $worksheet->getStyle('A4:R' . $lastRow)->getAlignment()
                    ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP)
                    ->setWrapText(true);
            }

            $widths = [
                'A' => 8, 'B' => 18, 'C' => 16, 'D' => 20, 'E' => 11, 'F' => 15,
                'G' => 18, 'H' => 15, 'I' => 10, 'J' => 20, 'K' => 28, 'L' => 16,
                'M' => 24, 'N' => 19, 'O' => 16, 'P' => 30, 'Q' => 16, 'R' => 30,
            ];
            foreach ($widths as $column => $width) {
                $worksheet->getColumnDimension($column)->setWidth($width);
            }

            $worksheet->getRowDimension(1)->setRowHeight(28);
            $worksheet->getRowDimension(2)->setRowHeight(22);
            $worksheet->getRowDimension(3)->setRowHeight(48);
            $worksheet->freezePane('A4');
            $worksheet->setAutoFilter('A3:R' . $lastRow);
            $worksheet->getPageSetup()
                ->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
                ->setFitToWidth(1)
                ->setFitToHeight(0);
            $worksheet->getPageSetup()->setFitToPage(true);
            $worksheet->getPageSetup()->setPrintArea('A1:R' . $lastRow);
        }

        $writer = new Xlsx($spreadsheet);
        $temp_file = tempnam(sys_get_temp_dir(), $filename);
        $writer->save($temp_file);

        return response()->download($temp_file, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"'
        ])->deleteFileAfterSend();
    }

    public function exportWord(ExportPendingStudentsRequest $request)
    {
        $filters = $request->only(['year', 'filiere', 'cohort']);

        $validation = $this->exportService->validateStudentsHaveStatus($filters);
        if ($validation) {
            return $this->errorResponse($validation['message'], 422);
        }

        $data = $this->exportService->prepareExportData($filters);
        $filename = $this->exportService->generateFilename('docx', $data);

        \Log::info('Export Word filename:', ['filename' => $filename]);

        $phpWord = new PhpWord();
        $section = $phpWord->addSection($data['isPrepa']
            ? ['orientation' => 'landscape']
            : ['orientation' => 'landscape', 'marginLeft' => 250, 'marginRight' => 250]);

        if ($data['isPrepa']) {
            $section->addText("Liste CUCA-CUO - {$data['department']}", ['bold' => true, 'size' => 16]);
            $section->addTextBreak();
            $section->addText("ETABLISSEMENT : Ecole Polytechnique d'Abomey-Calavi (EPAC)");
            $section->addText("DEPARTEMENT : Centre Autonome de Perfectionnement (CAP)");
            $section->addText("FORMATION : {$data['department']} ({$data['formation']})");
            $section->addText("ANNEE ACADEMIQUE : {$data['academicYear']}");
            $section->addTextBreak();

            $table = $section->addTable(['borderSize' => 6, 'borderColor' => '000000', 'cellMargin' => 80]);
            $table->addRow();
            $table->addCell(1000)->addText('N°', ['bold' => true]);
            $table->addCell(3000)->addText('Nom et prénoms', ['bold' => true]);
            $table->addCell(2000)->addText('Nationalité', ['bold' => true]);
            $table->addCell(2500)->addText('Spécialité', ['bold' => true]);
            $table->addCell(3000)->addText('Documents', ['bold' => true]);
            $table->addCell(2000)->addText('Avis CUCA', ['bold' => true]);
            $table->addCell(2000)->addText('Commentaire', ['bold' => true]);

            $i = 1;
            foreach ($data['pendingStudents'] as $student) {
                $table->addRow();
                $table->addCell(1000)->addText((string) $i);
                $table->addCell(3000)->addText($student->personalInformation->last_name . ' ' . $student->personalInformation->first_names);
                $table->addCell(2000)->addText($student->personalInformation->birth_country);
                $table->addCell(2500)->addText('Première année en Classes Préparatoires');
                $documents = is_string($student->documents) ? json_decode($student->documents, true) : $student->documents;
                $table->addCell(3000)->addText(implode(', ', array_keys($documents ?? [])));
                $table->addCell(2000)->addText($student->cuca_opinion === 'pending' ? 'Non défini' : $student->cuca_opinion);
                $table->addCell(2000)->addText($student->cuca_comment ?? '');

                $i++;
            }
        } else {
            $section->addText("FICHE D'EXAMEN DES DOSSIERS CUCA_CUO", ['bold' => true, 'size' => 16], ['alignment' => 'center']);
            $section->addText('ANNÉE ACADÉMIQUE ' . $data['academicYear'], ['bold' => true, 'size' => 10]);

            $table = $section->addTable([
                'borderSize' => 4,
                'borderColor' => '000000',
                'cellMargin' => 35,
                'layout' => \PhpOffice\PhpWord\Style\Table::LAYOUT_FIXED,
            ]);
            $columnWidths = [450, 840, 800, 1060, 570, 840, 880, 750, 570, 880, 1100, 750, 970, 880, 880, 1410, 880, 1410];

            $table->addRow(null, ['tblHeader' => true, 'cantSplit' => true]);
            $columnIndex = 0;
            foreach ($data['reviewColumns'] as $header) {
                $table->addCell($columnWidths[$columnIndex], ['valign' => 'center', 'bgColor' => 'F2F2F2'])
                    ->addText($header, ['bold' => true, 'size' => 6], ['alignment' => 'center']);
                $columnIndex++;
            }

            foreach ($data['reviewRows'] as $reviewRow) {
                $table->addRow(null, ['cantSplit' => true]);
                $columnIndex = 0;
                foreach (array_keys($data['reviewColumns']) as $key) {
                    $table->addCell($columnWidths[$columnIndex], ['valign' => 'top'])
                        ->addText((string) ($reviewRow[$key] ?? ''), ['size' => 6]);
                    $columnIndex++;
                }
            }
        }

        $temp_file = tempnam(sys_get_temp_dir(), $filename);

        $writer = IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($temp_file);

        return response()->download($temp_file, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"'
        ])->deleteFileAfterSend();
    }

    public function exportEmails(ExportPendingStudentsRequest $request)
    {
        \Log::channel('single')->info('=== DEBUT exportEmails ===');
        \Log::channel('single')->info('Request URL: ' . $request->fullUrl());
        \Log::channel('single')->info('Request Method: ' . $request->method());
        \Log::channel('single')->info('Auth header: ' . $request->header('Authorization'));

        $filters = $request->only(['year', 'filiere', 'cohort']);
        \Log::channel('single')->info('Filters:', $filters);

        $data = $this->exportService->prepareEmailsExportData($filters);
        \Log::channel('single')->info('Data prepared:', ['totalStudents' => $data['totalStudents'], 'academicYear' => $data['academicYear']]);

        $filename = $this->exportService->generateEmailsFilename($data);
        \Log::channel('single')->info('Filename generated:', ['filename' => $filename]);

        // Export Excel
        $filename = str_replace('.pdf', '.xlsx', $filename);

        $spreadsheet = new Spreadsheet();
        $worksheet = $spreadsheet->getActiveSheet();

        $row = 1;
        $worksheet->setCellValue('A' . $row, 'Liste des Emails - Étudiants en Attente');
        $worksheet->mergeCells('A1:C1');
        $worksheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $row += 2;
        $worksheet->setCellValue('A' . $row, 'Année Académique: ' . $data['academicYear']);
        $row++;
        $worksheet->setCellValue('A' . $row, 'Total étudiants: ' . $data['totalStudents']);
        $row++;
        $worksheet->setCellValue('A' . $row, 'Date: ' . $data['exportDate']);
        $row += 2;

        foreach ($data['studentsByDepartment'] as $departmentName => $students) {
            $worksheet->setCellValue('A' . $row, $departmentName . ' (' . $students->count() . ' étudiant(s))');
            $worksheet->mergeCells('A' . $row . ':C' . $row);
            $worksheet->getStyle('A' . $row)->getFont()->setBold(true);
            $row++;

            $worksheet->setCellValue('A' . $row, 'N°');
            $worksheet->setCellValue('B' . $row, 'Nom et Prénoms');
            $worksheet->setCellValue('C' . $row, 'Email');
            $worksheet->getStyle('A' . $row . ':C' . $row)->getFont()->setBold(true);
            $row++;

            $i = 1;
            foreach ($students as $student) {
                $worksheet->setCellValue('A' . $row, $i);
                $worksheet->setCellValue('B' . $row, $student->personalInformation->last_name . ' ' . $student->personalInformation->first_names);
                $worksheet->setCellValue('C' . $row, $student->personalInformation->email);
                $row++;
                $i++;
            }

            $emailList = $students->pluck('personalInformation.email')->implode(', ');
            $row++;
            $worksheet->setCellValue('A' . $row, 'Emails (copier-coller):');
            $worksheet->getStyle('A' . $row)->getFont()->setBold(true);
            $row++;
            $worksheet->setCellValue('A' . $row, $emailList);
            $worksheet->mergeCells('A' . $row . ':C' . $row);
            $row += 2;
        }

        $writer = new Xlsx($spreadsheet);
        $temp_file = tempnam(sys_get_temp_dir(), $filename);
        $writer->save($temp_file);

        return response()->download($temp_file, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"'
        ])->deleteFileAfterSend();
    }




    /*
     * Export PDF des étudiants validés par la CUO groupés par Prépa et Licence
     */
    public function exportValidatedStudents(ExportPendingStudentsRequest $request)
    {
        $filters = $request->only(['year', 'type']);
        
        if (empty($filters['year']) || $filters['year'] === 'all') {
            return $this->errorResponse('Veuillez sélectionner une année académique', 422);
        }
        
        if (empty($filters['type'])) {
            return $this->errorResponse('Veuillez sélectionner un type d\'étudiant', 422);
        }
        
        $data = $this->exportService->prepareValidatedStudentsByTypeExportData($filters);
        
        if ($data['totalStudents'] === 0) {
            return $this->errorResponse('Aucun étudiant validé trouvé pour cette année académique et ce type', 404);
        }
        
        $filename = $this->exportService->generateValidatedStudentsFilename($data);
        
        $pdf = Pdf::loadView('core::pdfs.liste-etudiants-valides-par-type', $data)
            ->setPaper('a4', 'landscape');
        
        $output = $pdf->output();
        
        return response()->make($output, 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }
    }

