<?php

namespace App\Services;

use ZipArchive;

final class RhReportWord
{
    public static function download(string $title,array $meta,array $tables,string $filename)
    {
        $path=tempnam(sys_get_temp_dir(),'cis-rh-');
        abort_unless($path,503,'Não foi possível preparar o documento.');
        try {
            $zip=new ZipArchive();
            abort_unless($zip->open($path,ZipArchive::OVERWRITE)===true,503,'Não foi possível criar o documento.');
            $zip->addFromString('[Content_Types].xml','<?xml version="1.0" encoding="UTF-8"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
            $zip->addFromString('_rels/.rels','<?xml version="1.0" encoding="UTF-8"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
            $body=self::paragraph($title,true,32);
            foreach ($meta as $line) $body.=self::paragraph($line);
            foreach ($tables as $table) {
                $body.=self::paragraph($table['title'],true,24);
                $body.='<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>'
                    .'<w:bottom w:val="single" w:sz="4" w:color="D6D0DF"/><w:insideH w:val="single" w:sz="4" w:color="D6D0DF"/>'
                    .'</w:tblBorders></w:tblPr><w:tblGrid>'.str_repeat('<w:gridCol/>',count($table['columns'])).'</w:tblGrid>';
                $body.=self::row($table['columns'],true);
                foreach ($table['rows'] as $row) $body.=self::row($row,false);
                $body.='</w:tbl>';
            }
            $body.=self::paragraph('Elaborado por ____________________    Conferido por ____________________');
            $zip->addFromString('word/document.xml','<?xml version="1.0" encoding="UTF-8"?>'
                .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
                .$body.'<w:sectPr><w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/>'
                .'<w:pgMar w:top="850" w:right="850" w:bottom="850" w:left="850"/></w:sectPr></w:body></w:document>');
            abort_unless($zip->close(),503,'Não foi possível concluir o documento.');
            return response()->download($path,$filename,[
                'Content-Type'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'Cache-Control'=>'no-store, private',
            ])->deleteFileAfterSend();
        } catch (\Throwable $error) {
            unlink($path);
            throw $error;
        }
    }

    private static function paragraph(string $value,bool $bold=false,int $size=20): string
    {
        $text=htmlspecialchars($value,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE|ENT_DISALLOWED,'UTF-8');
        return '<w:p><w:r><w:rPr>'.($bold?'<w:b/>':'').'<w:sz w:val="'.$size.'"/></w:rPr>'
            .'<w:t xml:space="preserve">'.$text.'</w:t></w:r></w:p>';
    }

    private static function row(array $cells,bool $heading): string
    {
        $xml='<w:tr><w:trPr><w:cantSplit/>'.($heading?'<w:tblHeader/>':'').'</w:trPr>';
        foreach ($cells as $cell) {
            $xml.='<w:tc>'.($heading?'<w:tcPr><w:shd w:fill="EEEAF6"/></w:tcPr>':'')
                .self::paragraph((string)$cell,$heading,18).'</w:tc>';
        }
        return $xml.'</w:tr>';
    }
}
