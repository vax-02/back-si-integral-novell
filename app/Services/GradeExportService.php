<?php

namespace App\Services;

use App\Models\EvaluationColumn;
use App\Models\Institution;
use App\Models\Parallel;
use App\Models\Qualification;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class GradeExportService
{
    private const NOTA_MINIMA = 61;

    // Centralizador: subject columns G(7)-S(19), Estado=T(20), Observaciones=U(21)
    private const CENTRAL_FIRST_SUBJECT_COL = 7;   // G

    private const CENTRAL_LAST_SUBJECT_COL = 19;   // S

    private const CENTRAL_ESTADO_COL = 20;          // T

    private const CENTRAL_OBS_COL = 21;             // U

    private const CENTRAL_FIRST_DATA_ROW = 14;

    private const CENTRAL_LAST_DATA_ROW = 43;

    private const CENTRAL_LAST_COL = 'U';

    // Detalle materia: F(6)=PromTeorica, G(7)=PromPractica, H(8)=CalFinal, I(9)=Recuperacion, J(10)=Estado
    private const DETAIL_PROM_TEORICA_COL = 6;      // F

    private const DETAIL_PROM_PRACTICA_COL = 7;     // G

    private const DETAIL_FINAL_COL = 8;             // H

    private const DETAIL_RECUPERACION_COL = 9;      // I

    private const DETAIL_ESTADO_COL = 10;           // J

    private const DETAIL_FIRST_DATA_ROW = 13;

    private const DETAIL_LAST_DATA_ROW = 47;

    private const DETAIL_LAST_COL = 'J';

    private Parallel $parallel;

    private int $year;

    private array $subjects;

    private $columnsBySubject;

    private array $students;

    private $qualifications;

    private $docentes;

    public function generate(int $parallelId, int $year): string
    {
        $this->parallel = Parallel::with('course.career')->findOrFail($parallelId);
        $this->year = $year;
        $this->loadData();

        $spreadsheet = IOFactory::load(storage_path('app/templates/centralizador.xlsx'));

        // Get the centralizador sheet
        $central = $spreadsheet->getSheetByName('Centralizador Calificaciones')
            ?? $spreadsheet->getSheetByName('Centralizador')
            ?? $spreadsheet->getActiveSheet();

        // Get first materia sheet as base template
        $baseSheet = null;
        foreach ($this->subjects as $subject) {
            $found = $spreadsheet->getSheetByName($subject->sigla);
            if ($found) {
                $baseSheet = $found;
                break;
            }
        }
        // Fallback: use any sheet that's not the centralizador or LISTA
        if (! $baseSheet) {
            foreach ($spreadsheet->getSheetNames() as $name) {
                if (! str_starts_with($name, 'Centralizador') && ! str_starts_with($name, 'LISTA')) {
                    $baseSheet = $spreadsheet->getSheetByName($name);
                    break;
                }
            }
        }

        // Remove all sheets except centralizador
        $keepNames = [$central->getTitle()];
        if ($baseSheet) {
            $keepNames[] = $baseSheet->getTitle();
        }

        foreach ($spreadsheet->getSheetNames() as $name) {
            if (in_array($name, $keepNames, true)) {
                continue;
            }
            $sheet = $spreadsheet->getSheetByName($name);
            if ($sheet) {
                $spreadsheet->removeSheetByIndex($spreadsheet->getIndex($sheet));
            }
        }

        $this->fillCentralizador($central);

        // Create a sheet for each subject
        foreach ($this->subjects as $subject) {
            if ($baseSheet) {
                $sheet = $baseSheet->copy();
            } else {
                $sheet = new Worksheet;
            }
            $sheet->setTitle($this->uniqueSheetTitle($spreadsheet, $subject->sigla));
            $spreadsheet->addSheet($sheet);
            $this->fillDetalleMateria($sheet, $subject);
        }

        // Remove the base template sheet
        if ($baseSheet && $spreadsheet->sheetNameExists($baseSheet->getTitle())) {
            $spreadsheet->removeSheetByIndex($spreadsheet->getIndex($baseSheet));
        }

        $this->cleanupBrokenReferences($spreadsheet);

        $writer = new Xlsx($spreadsheet);
        $path = tempnam(sys_get_temp_dir(), 'calif_').'.xlsx';
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    private function loadData(): void
    {
        $course = $this->parallel->course;
        $careerId = $course->career_id;
        $level = $course->level;
        $parallelId = $this->parallel->id;

        $this->subjects = Subject::where('career_id', $careerId)
            ->where('level', $level)
            ->orderBy('name')
            ->get()
            ->all();

        $subjectIds = array_map(fn ($s) => $s->id, $this->subjects);

        $this->columnsBySubject = EvaluationColumn::where('parallel_id', $parallelId)
            ->whereIn('subject_id', $subjectIds)
            ->orderBy('subject_id')
            ->orderBy('order')
            ->get()
            ->groupBy('subject_id');

        $qualifications = Qualification::where('course_id', $course->id)
            ->where('parallel_id', $parallelId)
            ->whereIn('subject_id', $subjectIds)
            ->where(function ($q) {
                $q->where('gestion', $this->year)
                  ->orWhere(function ($q2) {
                      $q2->whereNull('gestion')->whereYear('created_at', $this->year);
                  });
            })
            ->with(['details', 'student.user'])
            ->get();

        $this->qualifications = $qualifications->keyBy(fn ($q) => $q->student_id.'_'.$q->subject_id);

        $studentIds = $qualifications->pluck('student_id')->unique()->values();

        $this->students = Student::whereIn('id', $studentIds)
            ->with('user')
            ->get()
            ->sortBy(fn ($s) => $this->studentFullName($s))
            ->values()
            ->all();

        $this->docentes = DB::table('docente_subject')
            ->where('parallel_id', $parallelId)
            ->whereIn('subject_id', $subjectIds)
            ->where('status', 1)
            ->pluck('docente_id', 'subject_id')
            ->all();
    }

    private function studentFullName($student): string
    {
        $u = $student->user;

        return trim(($u->first_lastname ?? '').' '.($u->second_lastname ?? '').' '.($u->name ?? ''));
    }

    private function docenteName(int $subjectId): string
    {
        $docenteId = $this->docentes[$subjectId] ?? null;
        if (! $docenteId) {
            return '';
        }
        $docente = DB::table('docentes')
            ->join('users', 'users.id', '=', 'docentes.user_id')
            ->leftJoin('degrees', 'degrees.id', '=', 'docentes.degree_id')
            ->where('docentes.id', $docenteId)
            ->select('users.name', 'users.first_lastname', 'users.second_lastname', 'degrees.abbreviation')
            ->first();

        if (! $docente) {
            return '';
        }
        $name = trim(($docente->first_lastname ?? '').' '.($docente->second_lastname ?? '').' '.$docente->name);
        $abbreviation = $docente->abbreviation ?? '';

        return $abbreviation ? trim($abbreviation.' '.$name) : $name;
    }

    private function finalGrade(int $studentId, int $subjectId): ?float
    {
        $q = $this->qualifications->get($studentId.'_'.$subjectId);
        if (! $q) {
            return null;
        }
        if ($q->final_grade !== null) {
            return (float) $q->final_grade;
        }
        $grades = $this->columnGrades($studentId, $subjectId);
        if (count($grades) === 0) {
            return null;
        }

        return round(array_sum($grades) / count($grades), 2);
    }

    private function displayGrade(int $studentId, int $subjectId): ?float
    {
        $final = $this->finalGrade($studentId, $subjectId);
        $q = $this->qualifications->get($studentId.'_'.$subjectId);

        if ($final !== null && $q?->recovery_grade !== null && $final < self::NOTA_MINIMA) {
            return (float) $q->recovery_grade;
        }

        return $final;
    }

    /**
     * Calculate theoretical average for a student in a subject.
     * Uses columns with type='teorica' and weighted average (col.weight).
     */
    private function theoreticalAverage(int $studentId, int $subjectId): ?float
    {
        $q = $this->qualifications->get($studentId.'_'.$subjectId);
        if (! $q) {
            return null;
        }

        $columns = $this->columnsBySubject->get($subjectId);
        if (! $columns || $columns->isEmpty()) {
            return null;
        }

        $theoreticalColumns = $columns->filter(fn ($col) => $col->type === 'teorica');
        if ($theoreticalColumns->isEmpty()) {
            return null;
        }

        $sum = 0;
        $weightSum = 0;
        foreach ($q->details as $detail) {
            $col = $theoreticalColumns->firstWhere('id', $detail->evaluation_column_id);
            if ($col && $detail->grade !== null) {
                $sum += $detail->grade * $col->weight;
                $weightSum += $col->weight;
            }
        }

        return $weightSum > 0 ? round($sum / $weightSum, 2) : null;
    }

    /**
     * Calculate practical average for a student in a subject.
     * Uses columns with type='practica' and weighted average (col.weight).
     */
    private function practicalAverage(int $studentId, int $subjectId): ?float
    {
        $q = $this->qualifications->get($studentId.'_'.$subjectId);
        if (! $q) {
            return null;
        }

        $columns = $this->columnsBySubject->get($subjectId);
        if (! $columns || $columns->isEmpty()) {
            return null;
        }

        $practicalColumns = $columns->filter(fn ($col) => $col->type === 'practica');
        if ($practicalColumns->isEmpty()) {
            return null;
        }

        $sum = 0;
        $weightSum = 0;
        foreach ($q->details as $detail) {
            $col = $practicalColumns->firstWhere('id', $detail->evaluation_column_id);
            if ($col && $detail->grade !== null) {
                $sum += $detail->grade * $col->weight;
                $weightSum += $col->weight;
            }
        }

        return $weightSum > 0 ? round($sum / $weightSum, 2) : null;
    }

    private function columnGrades(int $studentId, int $subjectId): array
    {
        $q = $this->qualifications->get($studentId.'_'.$subjectId);
        if (! $q) {
            return [];
        }
        $grades = [];
        foreach ($q->details as $detail) {
            $grades[$detail->evaluation_column_id] = $detail->grade;
        }

        return $grades;
    }

    private function observacion(int $studentId): string
    {
        $grades = [];
        foreach ($this->subjects as $subject) {
            $g = $this->displayGrade($studentId, $subject->id);
            if ($g !== null) {
                $grades[] = $g;
            }
        }
        if (count($grades) === 0) {
            return 'Abandono';
        }
        $avg = array_sum($grades) / count($grades);

        return $avg >= self::NOTA_MINIMA ? 'APROBADO' : 'REPROBADO';
    }

    private function observacionSubject(?float $final): string
    {
        if ($final === null) {
            return 'Abandono';
        }

        return $final >= self::NOTA_MINIMA ? 'APROBADO' : 'REPROBADO';
    }

    private function getRegimen(): string
    {
        $career = $this->parallel->course->career;

        return (int) $career->type === 2 ? 'SEMESTRAL' : 'ANUAL';
    }

    private function fillCentralizador(Worksheet $sheet): void
    {
        $course = $this->parallel->course;
        $career = $course->career;
        $totalCols = self::CENTRAL_LAST_SUBJECT_COL - self::CENTRAL_FIRST_SUBJECT_COL + 1;

        // Colors from template
        $tealBg = '31869B';
        $lightBlueBg = 'DBEFF4';
        $whiteFont = 'FFFFFF';
        $lightBlueFont = 'B6DEE8';
        $darkTealFont = '215967';
        $blackFont = '000000';

        // Apply header row 7 styles (teal background, white/light blue font)
        $headerRow7 = array_merge(
            ['C', 'D', 'E', 'F'],
            $this->colRange(self::CENTRAL_FIRST_SUBJECT_COL, self::CENTRAL_LAST_SUBJECT_COL),
            ['T', 'U']
        );
        foreach ($headerRow7 as $col) {
            $style = $sheet->getStyle($col.'7');
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($tealBg);
            $style->getFont()->setColor(new Color($whiteFont))->setBold(true)->setName('Calibri')->setSize(11);
            $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Apply row 8 styles (teal background, light blue font for subject names)
        for ($c = self::CENTRAL_FIRST_SUBJECT_COL; $c <= self::CENTRAL_LAST_SUBJECT_COL; $c++) {
            $col = $this->colLetter($c);
            $style = $sheet->getStyle($col.'8');
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($tealBg);
            $style->getFont()->setColor(new Color($lightBlueFont))->setBold(true)->setName('Calibri')->setSize(10);
            $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Apply rows 9-12 styles (light blue background, dark teal font)
        $labelRows = ['9', '10', '11', '12'];
        foreach ($labelRows as $r) {
            $style = $sheet->getStyle('C'.$r);
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($tealBg);
            $style->getFont()->setColor(new Color($whiteFont))->setBold(true)->setName('Calibri')->setSize(11);

            $style = $sheet->getStyle('E'.$r);
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($lightBlueBg);
            $style->getFont()->setColor(new Color($darkTealFont))->setName('Calibri')->setSize(11);
        }

        // Apply row 13 styles (light blue background, dark teal font for column headers)
        $dataHeaderCols = ['C', 'D', 'F'];
        foreach ($dataHeaderCols as $col) {
            $style = $sheet->getStyle($col.'13');
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($lightBlueBg);
            $style->getFont()->setColor(new Color($darkTealFont))->setBold(true)->setName('Calibri')->setSize(11);
            $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Fill header info
        $institution = Institution::first();
        $sheet->setCellValue('E7', $this->year);
        $sheet->setCellValue('Q6', $institution->rm ?? '');
        $sheet->setCellValue('U5', mb_strtoupper($this->parallel->turno));
        $sheet->setCellValue('E10', mb_strtoupper($career->name));
        $sheet->setCellValue('E11', $this->getRegimen());
        $sheet->setCellValue('E12', mb_strtoupper($course->name).' - '.$this->parallel->paralelo);

        // Clear footer/signature data (rows 51-54, cols Q-U)
        foreach (range(51, 54) as $r) {
            foreach (['Q', 'R', 'S', 'T', 'U'] as $col) {
                $sheet->setCellValue($col.$r, '');
            }
        }

        // Fill subject siglas (row 7) and names (row 8)
        $used = 0;
        foreach ($this->subjects as $i => $subject) {
            if ($i >= $totalCols) {
                break;
            }
            $col = $this->colLetter(self::CENTRAL_FIRST_SUBJECT_COL + $i);
            $sheet->setCellValue($col.'7', $subject->sigla);
            $sheet->setCellValue($col.'8', $subject->name);
            $used++;
        }
        // Clear unused subject columns
        for ($c = self::CENTRAL_FIRST_SUBJECT_COL + $used; $c <= self::CENTRAL_LAST_SUBJECT_COL; $c++) {
            $col = $this->colLetter($c);
            $sheet->setCellValue($col.'7', '');
            $sheet->setCellValue($col.'8', '');
        }

        // Clear data rows
        $clearCols = array_merge(
            ['C', 'D', 'E', 'F'],
            $this->colRange(self::CENTRAL_FIRST_SUBJECT_COL, self::CENTRAL_LAST_SUBJECT_COL),
            ['T', 'U']
        );
        for ($r = self::CENTRAL_FIRST_DATA_ROW; $r <= self::CENTRAL_LAST_DATA_ROW; $r++) {
            foreach ($clearCols as $col) {
                $sheet->setCellValue($col.$r, '');
            }
        }

        // Extend rows if needed
        $n = count($this->students);
        if (self::CENTRAL_FIRST_DATA_ROW + $n - 1 > self::CENTRAL_LAST_DATA_ROW) {
            $extra = self::CENTRAL_FIRST_DATA_ROW + $n - 1 - self::CENTRAL_LAST_DATA_ROW;
            $this->extendRows(
                $sheet,
                self::CENTRAL_LAST_DATA_ROW + 1,
                $extra,
                self::CENTRAL_LAST_DATA_ROW,
                self::CENTRAL_LAST_COL,
                ['D{r}:E{r}']
            );
        }

        // Fill student data rows
        $row = self::CENTRAL_FIRST_DATA_ROW;

        foreach ($this->students as $index => $student) {
            $sheet->setCellValue('C'.$row, $index + 1);
            $sheet->setCellValue('D'.$row, $this->studentFullName($student));
            $sheet->setCellValue('F'.$row, $student->user->ci ?? '');

            // Fill grades for each subject
            foreach ($this->subjects as $i => $subject) {
                if ($i >= $totalCols) {
                    break;
                }
                $col = $this->colLetter(self::CENTRAL_FIRST_SUBJECT_COL + $i);
                $final = $this->displayGrade($student->id, $subject->id);
                $sheet->setCellValue($col.$row, $final ?? '');
                $sheet->getStyle($col.$row)->getFont()->setColor(new Color($blackFont))->setName('Arial')->setSize(11);
                $sheet->getStyle($col.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }

            // Estado and Observaciones (leave blank)
            $sheet->setCellValue('T'.$row, $this->observacion($student->id));
            $sheet->setCellValue('U'.$row, '');

            // Style for row number and name
            $sheet->getStyle('C'.$row)->getFont()->setName('Arial')->setSize(11);
            $sheet->getStyle('C'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('D'.$row)->getFont()->setName('Arial Narrow')->setSize(11);

            $row++;
        }

        $this->fillCentralizadorResumen($sheet, $n);
    }

    private function fillDetalleMateria(Worksheet $sheet, Subject $subject): void
    {
        $course = $this->parallel->course;
        $career = $course->career;

        // Colors from template
        $greenBg = '76923C';
        $whiteFont = 'FFFFFF';
        $blackFont = '000000';

        // Apply row 12 header styles (green background, white font)
        $headerCols = ['C', 'D', 'F', 'G', 'H', 'I', 'J'];
        foreach ($headerCols as $col) {
            $style = $sheet->getStyle($col.'12');
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($greenBg);
            $style->getFont()->setColor(new Color($whiteFont))->setBold(true)->setName('Arial')->setSize(10);
            $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Fill header info
        $sheet->setCellValue('E5', mb_strtoupper($career->name));
        $sheet->setCellValue('E6', $this->getRegimen());
        $sheet->setCellValue('E8', $subject->name);
        $sheet->setCellValue('J8', $subject->sigla);
        $sheet->setCellValue('E9', $this->docenteName($subject->id));
        $sheet->setCellValue('J9', mb_strtoupper($this->parallel->turno));
        $sheet->setCellValue('E10', mb_strtoupper($course->name).' - '.$this->parallel->paralelo);
        $sheet->setCellValue('J10', $this->year);

        // Style header info rows (bold labels)
        $labelCells = ['D5', 'D6', 'D7', 'D8', 'I8', 'D9', 'I9', 'D10', 'I10'];
        foreach ($labelCells as $cell) {
            $sheet->getStyle($cell)->getFont()->setBold(true)->setName('Calibri')->setSize(10)->setColor(new Color($blackFont));
        }
        $valueCells = ['E5', 'E6', 'E7', 'E8', 'J8', 'E9', 'J9', 'E10', 'J10'];
        foreach ($valueCells as $cell) {
            $sheet->getStyle($cell)->getFont()->setName('Calibri')->setSize(11)->setColor(new Color($blackFont));
            $sheet->getStyle($cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Clear existing data rows
        for ($r = self::DETAIL_FIRST_DATA_ROW; $r <= self::DETAIL_LAST_DATA_ROW; $r++) {
            $sheet->setCellValue('C'.$r, '');
            $sheet->setCellValue('D'.$r, '');
            $sheet->setCellValue('F'.$r, '');
            $sheet->setCellValue('G'.$r, '');
            $sheet->setCellValue('H'.$r, '');
            $sheet->setCellValue('I'.$r, '');
            $sheet->setCellValue('J'.$r, '');
        }

        // Extend rows if needed
        $nStudents = count($this->students);
        if (self::DETAIL_FIRST_DATA_ROW + $nStudents - 1 > self::DETAIL_LAST_DATA_ROW) {
            $extra = self::DETAIL_FIRST_DATA_ROW + $nStudents - 1 - self::DETAIL_LAST_DATA_ROW;
            $this->extendRows(
                $sheet,
                self::DETAIL_LAST_DATA_ROW + 1,
                $extra,
                self::DETAIL_LAST_DATA_ROW,
                self::DETAIL_LAST_COL,
                ['D{r}:E{r}']
            );
        }

        // Fill student data
        $row = self::DETAIL_FIRST_DATA_ROW;
        $theoryWeight = $subject->theory_weight ?? 0.3;
        $practiceWeight = $subject->practice_weight ?? 0.7;

        $inscritos = count($this->students);
        $aprobados = 0;
        $reprobados = 0;
        $abandono = 0;
        $noSePresento = 0;

        foreach ($this->students as $index => $student) {
            $sheet->setCellValue('C'.$row, $index + 1);
            $sheet->setCellValue('D'.$row, $this->studentFullName($student));

            $theoAvg = $this->theoreticalAverage($student->id, $subject->id);
            $pracAvg = $this->practicalAverage($student->id, $subject->id);
            $q = $this->qualifications->get($student->id.'_'.$subject->id);
            $storedFinal = $q?->final_grade !== null ? (float) $q->final_grade : null;

            $theoComponent = $theoAvg !== null ? round($theoAvg * $theoryWeight, 2) : null;
            $pracComponent = $pracAvg !== null ? round($pracAvg * $practiceWeight, 2) : null;

            // Datos históricos: Teórico + Práctico ya forman la nota final oficial.
            if ($storedFinal !== null && $theoAvg !== null && $pracAvg !== null
                && abs(($theoAvg + $pracAvg) - $storedFinal) <= 1.0) {
                $theoComponent = round($theoAvg, 2);
                $pracComponent = round($pracAvg, 2);
            }

            $sheet->setCellValue('F'.$row, $theoComponent !== null ? $theoComponent : '');
            $sheet->setCellValue('G'.$row, $pracComponent !== null ? $pracComponent : '');

            $computedFinal = ($theoComponent ?? 0) + ($pracComponent ?? 0);
            $final = $storedFinal ?? ($computedFinal > 0 ? round($computedFinal, 2) : null);
            $sheet->setCellValue('H'.$row, $final !== null ? $final : '');

            // Prueba de Recuperación
            $recovery = $q?->recovery_grade;
            $sheet->setCellValue('I'.$row, $recovery !== null ? $recovery : '');

            // Estado (considera recuperación cuando la nota final es menor a 61)
            $effectiveFinal = $final;
            if ($effectiveFinal !== null && $recovery !== null && $effectiveFinal < self::NOTA_MINIMA) {
                $effectiveFinal = (float) $recovery;
            }
            $obs = $this->observacionSubject($effectiveFinal);
            $sheet->setCellValue('J'.$row, $obs);

            if ($obs === 'APROBADO') {
                $aprobados++;
            } elseif ($obs === 'REPROBADO') {
                $reprobados++;
            } elseif ($obs === 'Abandono') {
                $abandono++;
            } else {
                $noSePresento++;
            }

            // Apply data row styles (black font, no bold, Arial)
            $dataCols = ['C', 'D', 'F', 'G', 'H', 'I', 'J'];
            foreach ($dataCols as $col) {
                $sheet->getStyle($col.$row)->getFont()->setName('Arial')->setSize(11)->setColor(new Color($blackFont))->setBold(false);
            }
            $sheet->getStyle('C'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('D'.$row)->getFont()->setName('Arial Narrow')->setSize(11);
            $sheet->getStyle('F'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('G'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('H'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('I'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('J'.$row)->getFont()->setName('Agency FB')->setSize(11);
            $sheet->getStyle('J'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_JUSTIFY);

            $row++;
        }

        $this->fillDetalleResumen($sheet, $nStudents, $inscritos, $aprobados, $reprobados, $abandono, $noSePresento);
    }

    private function fillCentralizadorResumen(Worksheet $sheet, int $inscritos): void
    {
        $aprobados = 0;
        $reprobados = 0;
        $abandonos = 0;

        foreach ($this->students as $student) {
            $grades = [];
            $hasAny = false;
            foreach ($this->subjects as $subject) {
                $g = $this->displayGrade($student->id, $subject->id);
                if ($g !== null) {
                    $hasAny = true;
                    $grades[] = $g;
                }
            }
            if (! $hasAny || count($grades) === 0) {
                $abandonos++;
                continue;
            }
            $avg = array_sum($grades) / count($grades);
            if ($avg >= self::NOTA_MINIMA) {
                $aprobados++;
            } else {
                $reprobados++;
            }
        }

        // El resumen está fijo en la plantilla (filas 54-57). Si se insertaron filas, se desplaza.
        $offset = max(0, (self::CENTRAL_FIRST_DATA_ROW + $inscritos - 1) - self::CENTRAL_LAST_DATA_ROW);
        $rIns = 54 + $offset;
        $rApr = 55 + $offset;
        $rRep = 56 + $offset;
        $rAba = 57 + $offset;

        $sheet->setCellValue('D' . $rIns, 'ESTUDIANTES INSCRITOS');
        $sheet->setCellValue('D' . $rApr, 'ESTUDIANTES APROBADOS');
        $sheet->setCellValue('D' . $rRep, 'ESTUDIANTES REPROBADOS');
        $sheet->setCellValue('D' . $rAba, 'ABANDONO');

        $sheet->setCellValue('G' . $rIns, $inscritos);
        $sheet->setCellValue('G' . $rApr, $aprobados);
        $sheet->setCellValue('G' . $rRep, $reprobados);
        $sheet->setCellValue('G' . $rAba, $abandonos);

        $pct = function (int $n) use ($inscritos): string {
            if ($inscritos <= 0) {
                return '0%';
            }
            $value = round(($n * 100) / $inscritos, 2);
            $formatted = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
            return $formatted . '%';
        };

        $sheet->setCellValue('H' . $rIns, $pct($inscritos));
        $sheet->setCellValue('H' . $rApr, $pct($aprobados));
        $sheet->setCellValue('H' . $rRep, $pct($reprobados));
        $sheet->setCellValue('H' . $rAba, $pct($abandonos));

        foreach ([$rIns, $rApr, $rRep, $rAba] as $r) {
            $sheet->getStyle('D' . $r)->getFont()->setName('Calibri')->setSize(11)->setBold(true)->setColor(new Color('000000'));
            $sheet->getStyle('G' . $r)->getFont()->setName('Calibri')->setSize(11)->setColor(new Color('000000'));
            $sheet->getStyle('H' . $r)->getFont()->setName('Calibri')->setSize(11)->setColor(new Color('000000'));
            $sheet->getStyle('G' . $r)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('H' . $r)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }
    }

    private function fillDetalleResumen(Worksheet $sheet, int $studentRows, int $inscritos, int $aprobados, int $reprobados, int $abandonos, int $noSePresento): void
    {
        // El resumen está en la plantilla debajo de la última fila de datos (47 => 50..55).
        // Si se insertaron filas extras, desplazamos el resumen.
        $offset = max(0, (self::DETAIL_FIRST_DATA_ROW + $studentRows - 1) - self::DETAIL_LAST_DATA_ROW);
        $base = 50 + $offset;

        $rows = [
            [$base + 1, 'Inscritos', $inscritos],
            [$base + 2, 'Aprobados', $aprobados],
            [$base + 3, 'Reprobados', $reprobados],
            [$base + 4, 'Abandono', $abandonos],
            [$base + 5, 'No Se Presento', $noSePresento],
        ];

        $sheet->setCellValue('G' . $base, 'RESUMEN');
        $sheet->setCellValue('I' . $base, 'TOTAL');
        $sheet->setCellValue('J' . $base, 'PORCENTAJE');

        foreach ([$base] as $r) {
            foreach (['G', 'I', 'J'] as $col) {
                $sheet->getStyle($col . $r)->getFont()->setBold(true)->setName('Arial')->setSize(10);
                $sheet->getStyle($col . $r)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
        }

        $pct = function (int $n) use ($inscritos): string {
            if ($inscritos <= 0) {
                return '0%';
            }
            $value = round(($n * 100) / $inscritos, 2);
            $formatted = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
            return $formatted . '%';
        };

        foreach ($rows as [$r, $label, $count]) {
            $sheet->setCellValue('G' . $r, $label);
            $sheet->setCellValue('I' . $r, $count);
            $sheet->setCellValue('J' . $r, $pct($count));

            $sheet->getStyle('G' . $r)->getFont()->setName('Arial')->setSize(10)->setBold(true)->setColor(new Color('000000'));
            $sheet->getStyle('I' . $r)->getFont()->setName('Arial')->setSize(10)->setColor(new Color('000000'));
            $sheet->getStyle('J' . $r)->getFont()->setName('Arial')->setSize(10)->setColor(new Color('000000'));
            $sheet->getStyle('I' . $r)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('J' . $r)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }
    }

    private function extendRows(Worksheet $sheet, int $insertBefore, int $count, int $sourceRow, string $lastCol, array $mergeRanges): void
    {
        $sheet->insertNewRowBefore($insertBefore, $count);
        for ($i = 0; $i < $count; $i++) {
            $newRow = $insertBefore + $i;
            $height = $sheet->getRowDimension($sourceRow)->getRowHeight();
            if ($height > 0) {
                $sheet->getRowDimension($newRow)->setRowHeight($height);
            }
            foreach (range('A', $lastCol) as $col) {
                $sheet->getStyle($col.$newRow)->applyFromArray($this->styleArrayFrom($sheet, $col.$sourceRow));
            }
            foreach ($mergeRanges as $range) {
                $sheet->mergeCells(str_replace('{r}', (string) $newRow, $range));
            }
        }
    }

    private function styleArrayFrom(Worksheet $sheet, string $cell): array
    {
        $st = $sheet->getStyle($cell);
        $f = $st->getFont();
        $fill = $st->getFill();
        $al = $st->getAlignment();
        $borders = $st->getBorders();

        $arr = [
            'font' => [
                'name' => $f->getName(),
                'size' => $f->getSize(),
                'bold' => $f->getBold(),
                'italic' => $f->getItalic(),
                'color' => ['rgb' => $f->getColor()->getRGB()],
            ],
            'fill' => [
                'fillType' => $fill->getFillType(),
                'startColor' => ['rgb' => $fill->getStartColor()->getRGB()],
                'endColor' => ['rgb' => $fill->getEndColor()->getRGB()],
            ],
            'alignment' => [
                'horizontal' => $al->getHorizontal(),
                'vertical' => $al->getVertical(),
                'wrapText' => $al->getWrapText(),
            ],
            'numberFormat' => ['formatCode' => $st->getNumberFormat()->getFormatCode()],
        ];

        $sides = ['top' => 'getTop', 'right' => 'getRight', 'bottom' => 'getBottom', 'left' => 'getLeft'];
        foreach ($sides as $side => $getter) {
            $border = $borders->$getter();
            $arr['borders'][$side] = [
                'borderStyle' => $border->getBorderStyle(),
                'color' => ['rgb' => $border->getColor()->getRGB()],
            ];
        }

        return $arr;
    }

    private function cleanupBrokenReferences(Spreadsheet $spreadsheet): void
    {
        $sheetNames = $spreadsheet->getSheetNames();

        foreach ($sheetNames as $name) {
            $sheet = $spreadsheet->getSheetByName($name);
            foreach ($sheet->getDataValidationCollection() as $cell => $validation) {
                $formula = $validation->getFormula1();
                if ($formula !== null && str_contains($formula, '#REF!')) {
                    $sheet->setDataValidation($cell, null);
                }
            }
        }

        $toRemove = [];
        foreach ($spreadsheet->getDefinedNames() as $definedName) {
            $refSheet = $this->referencedSheet($definedName->getValue());
            if ($refSheet !== null && ! in_array($refSheet, $sheetNames, true)) {
                $toRemove[] = [$definedName->getName(), $definedName->getWorksheet()];
            }
        }
        foreach ($toRemove as [$name, $worksheet]) {
            $spreadsheet->removeDefinedName($name, $worksheet);
        }
    }

    private function referencedSheet(string $formula): ?string
    {
        if (preg_match("/^'([^']+)'!/", $formula, $m)) {
            return $m[1];
        }
        if (preg_match('/^([A-Za-z0-9_ ]+)!/', $formula, $m)) {
            return $m[1];
        }

        return null;
    }

    private function uniqueSheetTitle(Spreadsheet $spreadsheet, string $title): string
    {
        $title = preg_replace('/[:\\\\\/?\*\[\]]/', '-', trim($title));
        $title = $title === '' ? 'Materia' : mb_substr($title, 0, 31);
        $base = $title;
        $i = 2;
        while ($spreadsheet->sheetNameExists($title)) {
            $title = mb_substr($base, 0, 27).' '.$i;
            $i++;
        }

        return $title;
    }

    private function colLetter(int $col): string
    {
        return Coordinate::stringFromColumnIndex($col);
    }

    private function colRange(int $from, int $to): array
    {
        $letters = [];
        for ($c = $from; $c <= $to; $c++) {
            $letters[] = $this->colLetter($c);
        }

        return $letters;
    }
}
