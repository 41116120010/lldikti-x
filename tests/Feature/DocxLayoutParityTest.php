<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\User;
use App\Services\DocxExportService;
use App\Services\SuratEdaranService;
use App\Support\DocumentLayout;
use Tests\Support\InspectsDocx;
use Tests\TestCase;

/**
 * The .docx export has to land in the same places the PDF does.
 *
 * Every assertion here is about an attribute that has to survive the trip into
 * word/document.xml. The failure mode this file exists to stop is specific and
 * it is quiet: PhpWord 0.18 accepts a call, writes no warning, and drops the
 * formatting. The document still opens, still looks like a document, and the
 * assertion that would have caught it is nowhere in sight.
 *
 * The three that cost the most time:
 *
 *  - A table whose width is written as w:type="auto" is sized by Word to its
 *    contents, and w:tblGrid is ignored. The seven column attendance table
 *    collapsed from 17 cm to about 11 cm while every cell width in the XML
 *    still read correctly.
 *  - Two <w:tbl> elements with nothing between them are one table to Word and
 *    to LibreOffice, so the ruled attendance grid was drawn straight across the
 *    borderless signature block below it.
 *  - addText() takes the run style second and the paragraph style third. Handing
 *    it a two element array in the second slot styles nothing at all, and the
 *    attendance header came out as unstyled, unbold, left aligned body text.
 */
class DocxLayoutParityTest extends TestCase
{
    use InspectsDocx;

    protected function tearDown(): void
    {
        $this->docxCleanup();

        parent::tearDown();
    }

    private function docxFor(Agenda $agenda): string
    {
        return app(DocxExportService::class)->exportBeritaAcara($agenda)->getContent();
    }

    public function test_every_table_declares_its_width_in_twips(): void
    {
        $body = $this->docxFor(Agenda::first());
        $expected = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm());

        $tables = $this->docxTables($body);
        $this->assertNotEmpty($tables, 'Dokumen harus memuat setidaknya satu tabel.');

        foreach ($tables as $index => $table) {
            $this->assertMatchesRegularExpression(
                '#<w:tblW w:w="'.$expected.'" w:type="dxa"/>#',
                $table,
                "Tabel #{$index} harus menyatakan lebarnya dalam twip, bukan auto. "
                .'Type auto membuat Word mengabaikan w:tblGrid dan membungkus kolom pada isi.'
            );
        }
    }

    public function test_no_two_tables_are_adjacent(): void
    {
        $xml = $this->docxXml($this->docxFor(Agenda::first()));

        // Two w:tbl siblings with nothing between them are read as ONE table, so
        // the first table's grid and borders silently apply to the second's rows.
        $this->assertSame(
            0,
            preg_match_all('#</w:tbl>\s*<w:tbl>#', $xml),
            'Tidak boleh ada dua tabel bersebelahan tanpa paragraf pemisah di antaranya.'
        );
    }

    public function test_only_the_ruled_tables_carry_a_border(): void
    {
        $body = $this->docxFor(Agenda::first());
        $xml = $this->docxAllXml($body);

        $ruled = 0;
        $borderless = 0;

        foreach (array_merge($this->docxHeaderTables($body), $this->docxTables($body)) as $table) {
            if (str_contains($table, '<w:tblBorders>')) {
                $ruled++;
            } else {
                $borderless++;
            }
        }

        // Only the attendance table is ruled; prose is now flowing paragraphs (not boxed tables).
        // Borderless tables: editable Kop Surat in Page 1 body, meeting details, signature block, and photo annex.
        $this->assertSame(1, $ruled, 'Hanya tabel kehadiran yang memakai w:tblBorders penuh.');
        $this->assertGreaterThanOrEqual(4, $borderless, 'Kop editable, detail rapat, tanda tangan, dan lampiran harus tanpa tblBorders.');
        $this->assertStringNotContainsString('w:sz="0"', $xml, 'Garis berukuran nol tetap digambar LibreOffice.');
    }

    public function test_signature_block_is_three_rows_wide_not_nine_rows_deep(): void
    {
        $body = $this->docxFor(Agenda::first());
        $table = $this->docxTableContaining($body, 'Mengetahui,');
        $rows = $this->docxRows($table);
        $signers = count($this->docxGridColumns($table));

        $this->assertGreaterThanOrEqual(2, $signers);
        $this->assertCount(
            1,
            $rows,
            'Blok tanda tangan harus tepat 1 baris berisi N kolom sejajar agar cantSplit mencegah pemecahan antar halaman.'
        );
        $this->assertMatchesRegularExpression('#<w:cantSplit(?:\s+w:val="1")?\s*/>#', $table);
        $this->assertCount(
            $signers,
            $rows[0],
            'Baris blok tanda tangan harus memuat satu sel per penanda tangan.'
        );

        foreach ($rows[0] as $idx => $cellXml) {
            $labelNeedle = $idx === 0 ? 'Mengetahui,' : 'Padang,';
            $posLabel = strpos($cellXml, $labelNeedle);
            $posRole = strpos($cellXml, $idx === 0 ? 'Pemimpin Rapat' : 'Notulis Rapat');
            $posNip = strpos($cellXml, 'NIP ');

            $this->assertNotFalse($posLabel, "Sel penandatangan #{$idx} harus memiliki label pembuka.");
            $this->assertNotFalse($posRole, "Sel penandatangan #{$idx} harus memiliki jabatan.");
            $this->assertNotFalse($posNip, "Sel penandatangan #{$idx} harus memiliki NIP.");
            $this->assertLessThan($posRole, $posLabel);
            $this->assertLessThan($posNip, $posRole);

            // If signature image is present in cell, it sits between role and NIP
            $posImg = strpos($cellXml, '<w:pict>');
            if ($posImg === false) {
                $posImg = strpos($cellXml, '<w:drawing>');
            }
            if ($posImg !== false) {
                $this->assertGreaterThan($posRole, $posImg);
                $this->assertLessThan($posNip, $posImg);
            }
        }
    }

    public function test_signature_text_sits_in_the_same_narrow_block_as_the_pdf(): void
    {
        $body = $this->docxFor(Agenda::first());
        $table = $this->docxTableContaining($body, 'Mengetahui,');
        $cells = $this->docxRows($table)[0] ?? [];

        $this->assertNotEmpty($cells);

        foreach ($cells as $idx => $cellXml) {
            $this->assertMatchesRegularExpression(
                '#<w:ind\b[^>]*w:left="140"#',
                $cellXml,
                "Sel penandatangan #{$idx} harus memakai indentasi kiri konsisten 140 twip untuk teks dan gambar."
            );

            preg_match_all('#<w:p\b[^>]*>.*?</w:p>#s', $cellXml, $paraMatches);
            foreach ($paraMatches[0] as $pXml) {
                $this->assertMatchesRegularExpression(
                    '#<w:ind\b[^>]*w:left="140"#',
                    $pXml,
                    "Setiap paragraf (teks/gambar TTD) pada sel penandatangan #{$idx} harus sejajar di indentasi kiri 140 twip."
                );
            }
        }
    }

    public function test_attendance_header_cells_are_actually_styled(): void
    {
        $body = $this->docxFor(Agenda::first());
        $table = $this->docxTableContaining($body, 'Nama Lengkap');
        $header = $this->docxRows($table)[0];

        $this->assertNotEmpty($header);

        foreach ($header as $index => $cell) {
            $this->assertStringContainsString(
                DocumentLayout::BODY_FONT,
                $cell,
                "Sel header #{$index} harus memakai Arial pada 8.5 pt."
            );
            $this->assertMatchesRegularExpression(
                '#<w:b w:val="1"/>#',
                $cell,
                "Sel header #{$index} harus tebal."
            );
        }

        // "No" and "Waktu" are centred, the wide name and NIP columns are not.
        $this->assertStringContainsString('<w:jc w:val="center"/>', $header[0]);
        $this->assertStringNotContainsString('<w:jc w:val="center"/>', $header[1]);
    }

    public function test_letterhead_rule_is_a_merged_cell_border(): void
    {
        $body = $this->docxFor(Agenda::first());
        $headerKopTables = array_values(array_filter(
            $this->docxHeaderTables($body),
            static fn (string $table): bool => str_contains($table, 'KEMENTERIAN PENDIDIKAN')
        ));
        $this->assertCount(0, $headerKopTables, 'Kop surat tidak boleh lagi dikunci di Header::FIRST.');

        $kopTables = array_values(array_filter(
            $this->docxTables($body),
            static fn (string $table): bool => str_contains($table, 'KEMENTERIAN PENDIDIKAN')
        ));
        $this->assertCount(1, $kopTables, 'Kop surat harus berada langsung di badan Halaman 1 (word/document.xml).');
        $kop = $kopTables[0];
        $eighths = DocumentLayout::ptToBorderEighths(DocumentLayout::RULE_WEIGHT_PT);
        $expectedWidth = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm());

        // Editable Kop in Page 1 body: 9071 dxa wide, zero negative tblInd bleed,
        // Times New Roman typography, and a 2.25pt solid bottom border on the cells.
        $this->assertStringNotContainsString('<w:tblBorders>', $kop);
        $this->assertStringContainsString('<w:tblW w:w="'.$expectedWidth.'" w:type="dxa"/>', $kop);
        $this->assertStringNotContainsString('w:w="-', $kop);
        $this->assertStringContainsString('Times New Roman', $kop);
        $this->assertStringContainsString('<w:bottom w:val="single" w:sz="'.$eighths.'"', $kop);
    }

    public function test_images_are_centred_except_the_block_signatures(): void
    {
        $body = $this->docxFor(Agenda::first());
        $tables = array_merge($this->docxHeaderTables($body), $this->docxTables($body));
        $centred = 0;
        $left = 0;

        foreach ($tables as $table) {
            foreach ($this->docxRows($table) as $row) {
                foreach ($row as $cell) {
                    if (! str_contains($cell, '<w:pict>')) {
                        continue;
                    }

                    if (str_contains($cell, '<w:jc w:val="center"/>')) {
                        $centred++;
                    } else {
                        $left++;
                    }
                }
            }
        }

        // The kop logo, selfies, attendance signatures, and annex photos are centred.
        // The two signatures inside the block follow its left aligned inner box,
        // exactly as in the PDF.
        $agenda = Agenda::first();
        $expectedCentred = 1
            + $agenda->attendances()->whereNotNull('selfie_path')->count()
            + $agenda->attendances()->whereNotNull('signature_path')->count()
            + $agenda->documentations()->count();

        $this->assertSame(2, $left, 'Hanya dua tanda tangan blok yang boleh rata kiri.');
        $this->assertGreaterThanOrEqual($expectedCentred, $centred, 'Gambar sisanya harus terpusat di dalam selnya.');
    }

    public function test_annex_frame_colour_matches_the_pdf(): void
    {
        $body = $this->docxFor(Agenda::first());
        $tables = $this->docxTables($body);

        // The annex is the last table in the document.
        $annex = end($tables);
        $this->assertNotFalse($annex);

        $this->assertStringContainsString(
            '<w:tcBorders>',
            $annex,
            'Setiap foto lampiran harus berbingkai, seperti di PDF.'
        );
        $this->assertStringContainsString(
            'w:color="'.DocumentLayout::PHOTO_FRAME_COLOR.'"',
            $annex,
            'Warna bingkai lampiran harus sama dengan PDF.'
        );
        $this->assertStringNotContainsString('<w:tblBorders>', $annex, 'Lampiran tidak punya garis pemisah kolom.');
    }

    public function test_docx_tables_avoid_legacy_start_alignment_and_sum_grid_columns_exactly(): void
    {
        $body = $this->docxFor(Agenda::first());
        $expectedBodyTwips = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm());

        foreach ($this->docxHeaderTables($body) as $index => $table) {
            $this->assertStringNotContainsString(
                '<w:jc w:val="start"/>',
                $table,
                "Header table #{$index} tidak boleh memakai w:jc start."
            );
            $this->assertSame(
                DocumentLayout::KOP_WIDTH_TWIPS,
                array_sum($this->docxGridColumns($table)),
                "Jumlah gridCol header table #{$index} harus sama persis dengan lebar Kop."
            );
        }

        foreach ($this->docxTables($body) as $index => $table) {
            $this->assertDoesNotMatchRegularExpression(
                '#<w:tblPr>(?:(?!</w:tblPr>).)*?<w:jc w:val="start"/>.*?</w:tblPr>#s',
                $table,
                "Body table #{$index} tidak boleh memakai w:jc start pada tblPr."
            );
            $this->assertSame(
                $expectedBodyTwips,
                array_sum($this->docxGridColumns($table)),
                "Jumlah gridCol body table #{$index} harus sama persis dengan tblW ({$expectedBodyTwips} dxa)."
            );
        }
    }

    public function test_empty_attendance_grid_span_matches_active_columns_for_default_and_minimal_configs(): void
    {
        $creator = User::where('role', 'administrator')->where('is_active', true)->firstOrFail();

        $emptyAgenda = Agenda::create([
            'judul_rapat' => 'Uji Presensi Kosong GridSpan OOXML',
            'kode_rapat' => 'EMPTY-GRID-'.uniqid(),
            'waktu_mulai' => now()->addDay(),
            'waktu_selesai' => now()->addDay()->addHour(),
            'tipe_rapat' => 'offline',
            'lokasi_ruang' => 'Ruang Sidang Uji',
            'status' => 'scheduled',
            'created_by' => $creator->id,
            'pimpinan_id' => $creator->id,
            'notulis_id' => $creator->id,
            'report_config' => [
                'show_attendance_table' => true,
                'show_nip' => true,
                'show_unit' => true,
                'show_attendance_time' => true,
                'show_selfie_photos' => true,
            ],
        ]);

        try {
            $defaultDocx = $this->docxFor($emptyAgenda);
            $defaultTable = $this->docxTableContaining($defaultDocx, 'Tidak ada data kehadiran peserta yang tercatat.');
            $defaultGrid = $this->docxGridColumns($defaultTable);

            $this->assertCount(7, $defaultGrid);
            $this->assertSame(DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm()), array_sum($defaultGrid));
            $this->assertStringContainsString('<w:gridSpan w:val="7"/>', $defaultTable);
            $this->assertAllTablesOoxmlGridConsistent($defaultDocx);

            $emptyAgenda->update([
                'report_config' => [
                    'show_attendance_table' => true,
                    'show_nip' => false,
                    'show_unit' => false,
                    'show_attendance_time' => false,
                    'show_selfie_photos' => false,
                ],
            ]);
            $emptyAgenda->refresh();

            $minimalDocx = $this->docxFor($emptyAgenda);
            $minimalTable = $this->docxTableContaining($minimalDocx, 'Tidak ada data kehadiran peserta yang tercatat.');
            $minimalGrid = $this->docxGridColumns($minimalTable);

            $this->assertCount(3, $minimalGrid);
            $this->assertSame(DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm()), array_sum($minimalGrid));
            $this->assertStringContainsString('<w:gridSpan w:val="3"/>', $minimalTable);
            $this->assertAllTablesOoxmlGridConsistent($minimalDocx);
        } finally {
            $emptyAgenda->forceDelete();
        }
    }

    private function assertAllTablesOoxmlGridConsistent(string $docxBytes): void
    {
        $allTables = array_merge($this->docxHeaderTables($docxBytes), $this->docxTables($docxBytes));
        $this->assertNotEmpty($allTables);

        foreach ($allTables as $index => $tableXml) {
            $this->assertDoesNotMatchRegularExpression(
                '#<w:tblPr>(?:(?!</w:tblPr>).)*?<w:jc w:val="start"/>.*?</w:tblPr>#s',
                $tableXml,
                "Tabel #{$index} tidak boleh memiliki w:jc start di tblPr."
            );

            $gridCols = $this->docxGridColumns($tableXml);
            $colCount = count($gridCols);
            $this->assertGreaterThan(0, $colCount, "Tabel #{$index} harus memiliki w:tblGrid.");

            if (preg_match('#<w:tblW w:w="(\d+)" w:type="dxa"/>#', $tableXml, $tblWMatch)) {
                $this->assertSame(
                    (int) $tblWMatch[1],
                    array_sum($gridCols),
                    "Tabel #{$index}: sum(w:gridCol/@w:w) harus sama persis dengan w:tblW/@w:w."
                );
            }

            foreach ($this->docxRows($tableXml) as $rowIndex => $cells) {
                $rowSpanSum = 0;
                foreach ($cells as $cellXml) {
                    if (preg_match('#<w:gridSpan w:val="(\d+)"/>#', $cellXml, $spanMatch)) {
                        $rowSpanSum += (int) $spanMatch[1];
                    } else {
                        $rowSpanSum += 1;
                    }
                }
                $this->assertSame(
                    $colCount,
                    $rowSpanSum,
                    "Tabel #{$index} baris #{$rowIndex}: sum(gridSpan)={$rowSpanSum} tidak sama dengan count(tblGrid)={$colCount}."
                );
            }
        }
    }

    public function test_berita_acara_and_surat_dinas_docx_letterheads_share_exact_spacing_and_double_space(): void
    {
        $agenda = Agenda::firstOrFail();
        $expectedWidth = DocumentLayout::cmToTwips(DocumentLayout::contentWidthCm());
        $eighths = DocumentLayout::ptToBorderEighths(DocumentLayout::RULE_WEIGHT_PT);

        $beritaAcaraDocx = $this->docxFor($agenda);
        $suratDinasDocx = app(SuratEdaranService::class)->renderDocx($agenda);

        $findBodyKop = function (string $docxBytes): string {
            $matches = array_values(array_filter(
                $this->docxTables($docxBytes),
                static fn (string $table): bool => str_contains($table, 'KEMENTERIAN PENDIDIKAN')
            ));

            return $matches[0] ?? '';
        };

        $baKop = $findBodyKop($beritaAcaraDocx);
        $sdKop = $findBodyKop($suratDinasDocx);

        foreach (['Berita Acara' => $baKop, 'Surat Dinas' => $sdKop] as $label => $kopXml) {
            $this->assertNotSame('', $kopXml, "Kop surat {$label} tidak ditemukan di badan Halaman 1.");
            $this->assertStringContainsString('<w:tblW w:w="'.$expectedWidth.'" w:type="dxa"/>', $kopXml, $label);
            $this->assertStringNotContainsString('w:w="-', $kopXml, "Kop {$label} tidak boleh memiliki tblInd negatif.");
            $this->assertStringContainsString('<w:bottom w:val="single" w:sz="'.$eighths.'"', $kopXml, $label);
            $this->assertStringContainsString('Times New Roman', $kopXml, $label);
            $this->assertStringContainsString('<w:sz w:val="32"/>', $kopXml, $label);
            $this->assertStringContainsString('<w:sz w:val="27"/>', $kopXml, $label);
            $this->assertStringContainsString('<w:sz w:val="22"/>', $kopXml, $label);
            $this->assertStringNotContainsString('w:lineRule="exact"', $kopXml, "Kop {$label} harus memakai line spacing proporsional.");
            $this->assertStringContainsString(
                'Laman lldikti10.kemdiktisaintek.go.id  Pos-el info.lldikti10@kemdiktisaintek.go.id',
                $kopXml,
                "Spasi ganda Laman/Pos-el harus dipertahankan pada Kop {$label}."
            );
        }
    }
}
