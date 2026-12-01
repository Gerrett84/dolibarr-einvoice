<?php
/* Copyright (C) 2026 Gerrett84
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/einvoicepdf.class.php
 * \ingroup    einvoice
 * \brief      Turn a PDF/A-3 into a ZUGFeRD / Factur-X invoice by embedding the XML
 *
 * The XML is added as an incremental update: the original bytes stay untouched, new objects
 * (embedded file, file specification, metadata with the Factur-X extension, catalog with /AF)
 * are appended with their own cross-reference section. Works with PDFs written by TCPDF
 * (classic xref table, uncompressed catalog and metadata), which is what Dolibarr produces.
 * No Dolibarr functions are used, so it can be tested on its own.
 */
class EInvoicePdf
{
	const FX_NS = 'urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#';
	const FILENAME = 'factur-x.xml';

	/**
	 * Embed the invoice XML.
	 *
	 * @param string $pdf  PDF content (PDF/A-3)
	 * @param string $xml  CII invoice
	 * @param array  $opts level (Factur-X conformance level, default 'EN 16931'), time (unix time of the file),
	 *                     files (further attachments: list of ['name', 'content', 'mime', 'desc'], AFRelationship /Supplement)
	 * @return array{pdf:string,error:string}
	 */
	public static function embed($pdf, $xml, array $opts = array())
	{
		$level = $opts['level'] ?? 'EN 16931';
		$time = (int) ($opts['time'] ?? time());
		$fail = function ($msg) {
			return array('pdf' => '', 'error' => $msg);
		};

		// Last trailer
		if (!preg_match_all('/startxref\s+(\d+)\s+%%EOF/', $pdf, $m)) {
			return $fail('no startxref');
		}
		$prevXref = (int) end($m[1]);
		if (substr($pdf, $prevXref, 4) !== 'xref') {
			return $fail('cross-reference stream, not supported');
		}
		$tpos = strpos($pdf, 'trailer', $prevXref);
		if ($tpos === false) {
			return $fail('no trailer');
		}
		$trailer = self::dict($pdf, strpos($pdf, '<<', $tpos));
		if ($trailer === null) {
			return $fail('trailer unreadable');
		}
		if (strpos($trailer, '/Encrypt') !== false) {
			return $fail('encrypted PDF');
		}
		if (!preg_match('#/Root\s+(\d+)\s+0\s+R#', $trailer, $r) || !preg_match('#/Size\s+(\d+)#', $trailer, $s)) {
			return $fail('no /Root or /Size in trailer');
		}
		$rootId = (int) $r[1];
		$size = (int) $s[1];
		$info = preg_match('#/Info\s+(\d+\s+0\s+R)#', $trailer, $i) ? $i[1] : '';
		$id = preg_match('#/ID\s*(\[[^\]]*\])#', $trailer, $d) ? $d[1] : '';

		// Catalog and metadata
		$catalog = self::object($pdf, $rootId);
		if ($catalog === null || strpos($catalog, '/Catalog') === false) {
			return $fail('catalog not found');
		}
		if (!preg_match('#/Metadata\s+(\d+)\s+0\s+R#', $catalog, $mm)) {
			return $fail('no XMP metadata, the PDF is not PDF/A');
		}
		$metaId = (int) $mm[1];
		$meta = self::object($pdf, $metaId);
		if ($meta === null || !preg_match('#stream\r?\n(.*)\r?\nendstream#s', $meta, $xm) || strpos($meta, '/Filter') !== false) {
			return $fail('XMP metadata unreadable');
		}
		$xmp = $xm[1];
		if (!preg_match('#<pdfaid:part>3</pdfaid:part>#', $xmp)) {
			return $fail('the PDF is not PDF/A-3');
		}
		$xmp = self::xmp($xmp, $level);
		if ($xmp === null) {
			return $fail('XMP metadata has an unexpected layout');
		}

		// Catalog: drop old /AF and embedded files, add ours
		$fileId = $size;
		$streamId = $size + 1;
		$cat = self::dict($catalog, strpos($catalog, '<<'));
		$cat = preg_replace('#/AF\s*(\[[^\]]*\]|\d+\s+0\s+R)#', '', $cat);
		// Further attachments (e.g. signed service report), visible in the attachment pane
		$extra = array();
		$next = $streamId + 1;
		foreach (($opts['files'] ?? array()) as $x) {
			$name = (string) ($x['name'] ?? '');
			if ($name === '' || $name === self::FILENAME || !isset($x['content'])) {
				continue;
			}
			$extra[$name] = array('spec' => $next, 'stream' => $next + 1) + $x;
			$next += 2;
		}
		$tree = array(self::FILENAME => $fileId);
		foreach ($extra as $name => $x) {
			$tree[$name] = $x['spec'];
		}
		ksort($tree, SORT_STRING); // name tree keys must be sorted
		$list = '';
		foreach ($tree as $name => $n) {
			$list .= self::str($name).' '.$n.' 0 R ';
		}
		$ef = '/EmbeddedFiles << /Names [ '.$list.'] >>';
		$npos = strpos($cat, '/Names');
		if ($npos !== false) {
			$open = strpos($cat, '<<', $npos);
			$names = self::dict($cat, $open);
			if ($names === null || trim(substr($cat, $npos + 6, $open - $npos - 6)) !== '') {
				return $fail('catalog /Names is not a direct dictionary');
			}
			$inner = substr($names, 2, -2);
			$epos = strpos($inner, '/EmbeddedFiles');
			if ($epos !== false) {
				$eopen = strpos($inner, '<<', $epos);
				$old = self::dict($inner, $eopen);
				$inner = substr($inner, 0, $epos).substr($inner, $eopen + strlen($old));
			}
			$cat = substr($cat, 0, $open).'<<'.$inner.' '.$ef.' >>'.substr($cat, $open + strlen($names));
		} else {
			$cat = substr($cat, 0, -2).' /Names << '.$ef.' >> >>';
		}
		$cat = substr($cat, 0, -2).' /AF [ '.implode(' 0 R ', array_values($tree)).' 0 R ] >>';

		// New objects
		$date = self::pdfDate($time);
		$raw = $xml;
		$packed = gzcompress($raw);
		$objects = array();
		$objects[$fileId] = '<< /Type /Filespec /F '.self::str(self::FILENAME).' /UF '.self::str(self::FILENAME)
			.' /Desc '.self::str('Factur-X / ZUGFeRD invoice').' /AFRelationship /Alternative'
			.' /EF << /F '.$streamId.' 0 R /UF '.$streamId.' 0 R >> >>';
		$objects[$streamId] = '<< /Type /EmbeddedFile /Subtype /text#2Fxml /Filter /FlateDecode /Length '.strlen($packed)
			.' /Params << /Size '.strlen($raw).' /ModDate '.self::str($date).' /CheckSum <'.md5($raw).'> >> >>'
			."\nstream\n".$packed."\nendstream";
		foreach ($extra as $name => $x) {
			$raw2 = (string) $x['content'];
			$packed2 = gzcompress($raw2);
			$mime = str_replace('/', '#2F', (string) ($x['mime'] ?? 'application/octet-stream'));
			$objects[$x['spec']] = '<< /Type /Filespec /F '.self::str($name).' /UF '.self::str($name)
				.' /Desc '.self::str((string) ($x['desc'] ?? $name)).' /AFRelationship /Supplement'
				.' /EF << /F '.$x['stream'].' 0 R /UF '.$x['stream'].' 0 R >> >>';
			$objects[$x['stream']] = '<< /Type /EmbeddedFile /Subtype /'.$mime.' /Filter /FlateDecode /Length '.strlen($packed2)
				.' /Params << /Size '.strlen($raw2).' /ModDate '.self::str($date).' /CheckSum <'.md5($raw2).'> >> >>'
				."\nstream\n".$packed2."\nendstream";
		}
		$objects[$metaId] = '<< /Type /Metadata /Subtype /XML /Length '.strlen($xmp).' >>'."\nstream\n".$xmp."\nendstream";
		$objects[$rootId] = $cat;
		ksort($objects);

		$out = $pdf;
		if (substr($out, -1) !== "\n") {
			$out .= "\n";
		}
		$offsets = array();
		foreach ($objects as $n => $body) {
			$offsets[$n] = strlen($out);
			$out .= $n." 0 obj\n".$body."\nendobj\n";
		}
		$xref = strlen($out);
		$out .= "xref\n";
		foreach ($offsets as $n => $ofs) {
			$out .= $n." 1\n".sprintf('%010d', $ofs)." 00000 n \n";
		}
		$out .= "trailer\n<< /Size ".$next.' /Root '.$rootId.' 0 R'.($info !== '' ? ' /Info '.$info : '')
			.($id !== '' ? ' /ID '.$id : '').' /Prev '.$prevXref." >>\nstartxref\n".$xref."\n%%EOF\n";
		return array('pdf' => $out, 'error' => '');
	}

	/**
	 * XML embedded in a PDF written by embed(), or ''.
	 *
	 * @param string $pdf PDF content
	 * @return string
	 */
	public static function extract($pdf)
	{
		// The XML is the one stream of type text/xml; further attachments are other types
		$pos = strrpos($pdf, '/Type /EmbeddedFile /Subtype /text#2Fxml ');
		if ($pos === false) {
			return '';
		}
		$start = strpos($pdf, "stream\n", $pos);
		if ($start === false || !preg_match('#/Length (\d+)#', substr($pdf, $pos, $start - $pos), $l)) {
			return '';
		}
		$data = @gzuncompress(substr($pdf, $start + 7, (int) $l[1]));
		return $data === false ? '' : $data;
	}

	/**
	 * Add the Factur-X schema and properties to TCPDF's XMP.
	 *
	 * @param string $xmp   XMP packet
	 * @param string $level Conformance level
	 * @return string|null
	 */
	private static function xmp($xmp, $level)
	{
		// Remove what an earlier run added
		$xmp = preg_replace('#\s*<rdf:Description rdf:about="" xmlns:fx="[^"]*">.*?</rdf:Description>#s', '', $xmp);
		$xmp = preg_replace('#\s*<rdf:li rdf:parseType="Resource">\s*<pdfaSchema:namespaceURI>'.preg_quote(self::FX_NS, '#').'</pdfaSchema:namespaceURI>.*?</pdfaSchema:property>\s*</rdf:li>#s', '', $xmp);

		$prop = function ($name, $desc) {
			return '<rdf:li rdf:parseType="Resource"><pdfaProperty:name>'.$name.'</pdfaProperty:name>'
				.'<pdfaProperty:valueType>Text</pdfaProperty:valueType><pdfaProperty:category>external</pdfaProperty:category>'
				.'<pdfaProperty:description>'.$desc.'</pdfaProperty:description></rdf:li>';
		};
		$schema = "\n\t\t\t\t\t".'<rdf:li rdf:parseType="Resource">'
			.'<pdfaSchema:namespaceURI>'.self::FX_NS.'</pdfaSchema:namespaceURI>'
			.'<pdfaSchema:prefix>fx</pdfaSchema:prefix>'
			.'<pdfaSchema:schema>Factur-X PDFA Extension Schema</pdfaSchema:schema>'
			.'<pdfaSchema:property><rdf:Seq>'
			.$prop('DocumentFileName', 'Name of the embedded XML invoice file')
			.$prop('DocumentType', 'INVOICE')
			.$prop('Version', 'The actual version of the Factur-X XML schema')
			.$prop('ConformanceLevel', 'The conformance level of the embedded Factur-X data')
			.'</rdf:Seq></pdfaSchema:property></rdf:li>';
		$end = '</rdf:Bag>';
		$p = strpos($xmp, '</pdfaExtension:schemas>');
		$b = $p === false ? false : strrpos(substr($xmp, 0, $p), $end);
		$rdfEnd = strrpos($xmp, '</rdf:RDF>');
		if ($b === false || $rdfEnd === false) {
			return null;
		}
		$fx = "\t\t".'<rdf:Description rdf:about="" xmlns:fx="'.self::FX_NS.'">'
			.'<fx:DocumentType>INVOICE</fx:DocumentType>'
			.'<fx:DocumentFileName>'.self::FILENAME.'</fx:DocumentFileName>'
			.'<fx:Version>1.0</fx:Version>'
			.'<fx:ConformanceLevel>'.htmlspecialchars($level, ENT_XML1).'</fx:ConformanceLevel>'
			.'</rdf:Description>'."\n\t";
		// Insert the property block first (it comes later in the packet), then the schema
		$xmp = substr($xmp, 0, $rdfEnd).$fx.substr($xmp, $rdfEnd);
		return substr($xmp, 0, $b).$schema."\n\t\t\t\t".substr($xmp, $b);
	}

	/**
	 * Body of object "n 0 obj ... endobj" (last definition wins), or null.
	 *
	 * @param string $pdf PDF
	 * @param int    $n   Object number
	 * @return string|null
	 */
	private static function object($pdf, $n)
	{
		if (!preg_match_all('/(?<![0-9])'.$n.'\s+0\s+obj\b/', $pdf, $m, PREG_OFFSET_CAPTURE)) {
			return null;
		}
		$start = end($m[0])[1] + strlen(end($m[0])[0]);
		$stop = strpos($pdf, 'endobj', $start);
		return $stop === false ? null : trim(substr($pdf, $start, $stop - $start));
	}

	/**
	 * Balanced dictionary "<< ... >>" starting at $pos.
	 *
	 * @param string    $s   Text
	 * @param int|false $pos Position of "<<"
	 * @return string|null
	 */
	private static function dict($s, $pos)
	{
		if ($pos === false || substr($s, $pos, 2) !== '<<') {
			return null;
		}
		$depth = 0;
		$len = strlen($s);
		for ($i = $pos; $i < $len - 1; $i++) {
			$c = $s[$i];
			if ($c === '(') {
				// skip literal string
				$lvl = 0;
				for (; $i < $len; $i++) {
					if ($s[$i] === '\\') {
						$i++;
					} elseif ($s[$i] === '(') {
						$lvl++;
					} elseif ($s[$i] === ')' && --$lvl === 0) {
						break;
					}
				}
			} elseif ($c === '<' && $s[$i + 1] === '<') {
				$depth++;
				$i++;
			} elseif ($c === '>' && $s[$i + 1] === '>') {
				$depth--;
				$i++;
				if ($depth === 0) {
					return substr($s, $pos, $i + 1 - $pos);
				}
			}
		}
		return null;
	}

	/**
	 * @param string $s Text
	 * @return string PDF literal string
	 */
	private static function str($s)
	{
		return '('.strtr($s, array('\\' => '\\\\', '(' => '\\(', ')' => '\\)')).')';
	}

	/**
	 * @param int $t Unix time
	 * @return string PDF date
	 */
	private static function pdfDate($t)
	{
		$o = date('O', $t);
		return 'D:'.date('YmdHis', $t).substr($o, 0, 3)."'".substr($o, 3, 2)."'";
	}
}
