<?php

namespace App\Support\Pdf;

use FPDF;

class ParticipantRosterPdf extends FPDF
{
    private const ROW_HEIGHT = 5.0;

    public function __construct(
        private string $competitionName,
        private string $competitionDate,
        private string $generatedAt,
    ) {
        parent::__construct('P', 'mm', 'Letter');
        $this->SetAutoPageBreak(true, 18);
        $this->SetMargins(12, 14, 12);
    }

    /**
     * @param  list<array{name: string, team: string, gender: string, age: string}>  $rows
     */
    public function build(array $rows): void
    {
        $this->AddPage();

        if ($rows === []) {
            $this->SetFont('Helvetica', 'I', 10);
            $this->Cell(0, 6, $this->encode('No participants registered.'), 0, 1, 'L');

            return;
        }

        $this->SetFont('Helvetica', '', 9);

        foreach ($rows as $index => $row) {
            if ($this->GetY() + self::ROW_HEIGHT > $this->PageBreakTrigger) {
                $this->AddPage();
                $this->SetFont('Helvetica', '', 9);
            }

            $this->rowCells(
                (string) ($index + 1),
                $row['name'],
                $row['team'],
                $row['gender'],
                $row['age'],
            );
        }

        $this->SetDrawColor(0);
        $this->Line(12, $this->GetY(), 204, $this->GetY());
    }

    public function Header(): void
    {
        $this->SetFont('Helvetica', '', 8);
        $this->Cell(0, 4, $this->encode('Alphabetical Roster · '.$this->generatedAt), 0, 0, 'L');
        $this->Cell(0, 4, $this->encode('Page '.$this->PageNo()), 0, 1, 'R');
        $this->SetFont('Helvetica', 'B', 10);
        $this->Cell(0, 5, $this->encode($this->competitionName.' - '.$this->competitionDate), 0, 1, 'C');
        $this->SetFont('Helvetica', 'B', 9);
        $this->Cell(0, 5, $this->encode('Alphabetical Roster'), 0, 1, 'C');
        $this->Ln(1);

        $this->SetFont('Helvetica', 'B', 9);
        $this->rowCells('', 'Name', 'Team', 'Gen', 'Age');
        $this->SetDrawColor(0);
        $this->Line(12, $this->GetY(), 204, $this->GetY());
        $this->Ln(1);
    }

    private function rowCells(string $number, string $name, string $team, string $gender, string $age): void
    {
        $this->Cell(12, self::ROW_HEIGHT, $this->encode($number), 0, 0, 'R');
        $this->Cell(2, self::ROW_HEIGHT, '', 0, 0);
        $this->Cell(84, self::ROW_HEIGHT, $this->encode($this->truncate($name, 44)), 0, 0, 'L');
        $this->Cell(70, self::ROW_HEIGHT, $this->encode($this->truncate($team, 38)), 0, 0, 'L');
        $this->Cell(12, self::ROW_HEIGHT, $this->encode($gender), 0, 0, 'C');
        $this->Cell(12, self::ROW_HEIGHT, $this->encode($age), 0, 1, 'R');
    }

    private function truncate(string $value, int $max): string
    {
        if (strlen($value) <= $max) {
            return $value;
        }

        return substr($value, 0, $max - 1).'.';
    }

    private function encode(string $value): string
    {
        $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $value);

        return $converted === false ? $value : $converted;
    }
}
