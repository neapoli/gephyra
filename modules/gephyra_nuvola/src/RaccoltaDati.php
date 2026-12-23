<?php

namespace Drupal\gephyra_nuvola;

/**
 * I dati di un finanziamento raccolti dai PDF dei suoi documenti.
 *
 * I documenti si danno dal più vecchio, e ci si ferma appena trovati CUP e
 * importo, comunque entro MASSIMO_DOCUMENTI: di solito bastano i primi due o
 * tre (il decreto di assunzione in bilancio è fra i primi), ma a volte i
 * primi PDF non si leggono o non citano il CUP. Leggere il testo costa tempo
 * e memoria, e non serve continuare dopo.
 *
 * CUP e codice del progetto sono gli stessi in tutti i documenti: vale quello
 * che compare più spesso. L'importo invece si prende solo dal decreto di
 * assunzione in bilancio, dove c'è il totale: negli altri documenti le cifre
 * sono tante (compensi, quote, lotti) e non si saprebbe quale scegliere. Nel
 * decreto si prende la cifra più alta, che è il totale finanziato.
 */
class RaccoltaDati {

  /**
   * Oltre questo numero di documenti non si legge più niente.
   */
  const MASSIMO_DOCUMENTI = 10;

  /**
   * Quanti documenti sono stati cominciati.
   */
  protected int $documenti = 0;

  /**
   * L'oggetto del documento di cui si stanno dando i file.
   */
  protected string $oggetto = '';

  /**
   * Quanti PDF sono stati letti.
   */
  protected int $pdf = 0;

  /**
   * I CUP trovati.
   *
   * @var string[]
   */
  protected array $cup = [];

  /**
   * I codici dei progetti trovati.
   *
   * @var string[]
   */
  protected array $codici = [];

  /**
   * Il totale di ciascun decreto di assunzione in bilancio, in ordine.
   *
   * @var float[]
   */
  protected array $importi = [];

  /**
   * Comincia un documento: i file dati dopo sono suoi.
   *
   * @param string $oggetto
   *   L'oggetto del documento su Nuvola.
   */
  public function documento(string $oggetto): void {
    $this->documenti++;
    $this->oggetto = $oggetto;
  }

  /**
   * Dice se non serve leggere altro.
   *
   * Vero quando ci sono CUP e importo, o dopo MASSIMO_DOCUMENTI documenti.
   * Il codice del progetto non conta: è facoltativo, e si prende da quello
   * che si è letto.
   */
  public function basta(): bool {
    return ($this->cup() !== NULL && $this->importo() !== NULL) || $this->documenti > self::MASSIMO_DOCUMENTI;
  }

  /**
   * Aggiunge il contenuto di un file del documento cominciato.
   *
   * @param string $contenuto
   *   Il contenuto del file: se non è un PDF leggibile non si ricava niente.
   */
  public function aggiungi(string $contenuto): void {
    if ($this->basta()) {
      return;
    }
    $oggetto = $this->oggetto;
    if (str_starts_with($contenuto, '%PDF')) {
      $this->pdf++;
    }
    $testo = DatiPdf::testo($contenuto);
    if ($testo === '') {
      return;
    }
    $this->cup = array_merge($this->cup, DatiPdf::cup($testo));
    $this->codici = array_merge($this->codici, DatiPdf::codici($testo));
    if (preg_match('/assunzion|bilancio/iu', $oggetto) && ($importi = DatiPdf::importi($testo))) {
      $this->importi[] = max($importi);
    }
  }

  /**
   * Quanti PDF sono stati letti, anche quelli da cui non si è ricavato niente.
   */
  public function pdfLetti(): int {
    return $this->pdf;
  }

  /**
   * Il CUP, o NULL se non si è trovato.
   */
  public function cup(): ?string {
    return DatiPdf::piuFrequente($this->cup);
  }

  /**
   * Il codice del progetto, o NULL se non si è trovato.
   */
  public function codice(): ?string {
    return DatiPdf::piuFrequente($this->codici);
  }

  /**
   * L'importo del primo decreto di assunzione in bilancio, o NULL.
   */
  public function importo(): ?float {
    return $this->importi[0] ?? NULL;
  }

}
