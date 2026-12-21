<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

/**
 * Un PDF d'une page qui porte du texte, écrit sans outil, pour les tests et les bancs d'essai
 * d'une application : une ligne par ligne donnée, en Helvetica.
 */
final class TinyPdf
{
    /**
     * @param list<string> $lines les lignes de la page, en UTF-8 ; ce que Windows-1252 n'a pas se perd
     *
     * @return string les octets du PDF
     */
    public static function of(array $lines): string
    {
        $text = 'BT /F1 14 Tf 60 780 Td 20 TL';

        foreach ($lines as $line) {
            $latin = (string) mb_convert_encoding($line, 'Windows-1252', 'UTF-8');
            $text .= ' ('.strtr($latin, ['\\' => '\\\\', '(' => '\(', ')' => '\)']).') Tj T*';
        }

        $text .= ' ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Length '.\strlen($text)." >>\nstream\n".$text."\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $index => $object) {
            $offsets[] = \strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }

        $xref = \strlen($pdf);
        $pdf .= "xref\n0 ".(\count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= \sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size ".(\count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }
}
