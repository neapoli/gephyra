<?php

namespace Drupal\gephyra_nuvola;

use Smalot\PdfParser\Parser;

/**
 * Testo dei PDF di Nuvola e i dati di un finanziamento che vi si trovano.
 *
 * Il testo si legge con smalot/pdfparser, in PHP puro: gira su qualsiasi
 * hosting. La libreria è facoltativa: senza, i finanziamenti si importano lo
 * stesso, con i campi da compilare a mano.
 *
 * Si leggono solo i PDF che contengono testo: una scansione è un'immagine, e
 * da lì non si ricava niente.
 */
class DatiPdf {

  /**
   * Oltre questa dimensione il PDF non si legge: la memoria non basterebbe.
   */
  const DIMENSIONE_MASSIMA = 15 * 1024 * 1024;

  /**
   * Dice se la libreria per leggere i PDF è installata.
   */
  public static function disponibile(): bool {
    return class_exists(Parser::class);
  }

  /**
   * Il testo di un PDF; vuoto se non è un PDF o non si legge.
   */
  public static function testo(string $contenuto): string {
    if (!self::disponibile() || !str_starts_with($contenuto, '%PDF') || strlen($contenuto) > self::DIMENSIONE_MASSIMA) {
      return '';
    }
    try {
      $testo = (new Parser())->parseContent($contenuto)->getText();
    }
    catch (\Throwable $e) {
      // Alcuni PDF (firmati in modo particolare, malformati) non si aprono:
      // si va avanti con gli altri.
      return '';
    }
    return preg_replace('/[ \t\x{00A0}]+/u', ' ', $testo) ?? '';
  }

  /**
   * I CUP scritti nel testo, con l'etichetta «CUP» davanti.
   *
   * Il CUP ha 15 caratteri: una lettera, due cifre, una lettera, undici cifre
   * (ad esempio I14D22003430006). Senza etichetta non si prende: lo stesso
   * schema potrebbe essere un altro codice.
   *
   * @return string[]
   *   I CUP trovati, anche ripetuti.
   */
  public static function cup(string $testo): array {
    preg_match_all('/C\.?\s?U\.?\s?P\.?[\s:.\-–n°r]*([A-Z]\d{2}[A-Z]\d{11})(?!\d)/u', $testo, $m);
    return $m[1];
  }

  /**
   * I codici dei progetti scritti nel testo.
   *
   * PNRR (M4C1I3.2-2022-962-P-18966) e fondi strutturali
   * (13.1.1A-FESRPON-LO-2021-279, 10.8.1.B2-FDRPOC-LO-2025-8,
   * ESO4.6.A4.A-FSEPN-LO-2026-1333).
   *
   * @return string[]
   *   I codici trovati, anche ripetuti.
   */
  public static function codici(string $testo): array {
    preg_match_all('/\b(M\dC\dI\d+\.\d+-\d{4}-\d+-P-\d+|[A-Z0-9]+(?:\.[A-Z0-9]+)+-[A-Z]{3,8}-[A-Z]{2}-\d{4}-\d+)/u', $testo, $m);
    return $m[1];
  }

  /**
   * Gli importi in euro scritti nel testo.
   *
   * @return float[]
   *   Gli importi maggiori di zero.
   */
  public static function importi(string $testo): array {
    preg_match_all('/(?:€|\beuro\b)\s*(\d{1,3}(?:\.\d{3})*,\d{2})|(\d{1,3}(?:\.\d{3})*,\d{2})\s*(?:€|\beuro\b)/iu', $testo, $m);
    $importi = [];
    foreach (array_merge($m[1], $m[2]) as $cifra) {
      if ($cifra === '') {
        continue;
      }
      $valore = (float) str_replace(['.', ','], ['', '.'], $cifra);
      if ($valore > 0) {
        $importi[] = $valore;
      }
    }
    return $importi;
  }

  /**
   * Il valore che compare più volte; NULL se non ce n'è nessuno.
   *
   * @param string[] $valori
   *   I valori trovati.
   */
  public static function piuFrequente(array $valori): ?string {
    if (!$valori) {
      return NULL;
    }
    $conti = array_count_values($valori);
    arsort($conti);
    return (string) array_key_first($conti);
  }

}
