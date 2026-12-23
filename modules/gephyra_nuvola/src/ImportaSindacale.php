<?php

namespace Drupal\gephyra_nuvola;

use Drupal\Component\Utility\Html;
use Drupal\gephyra\Exception\GephyraException;

/**
 * Importa come Notizie i documenti della bacheca sindacale di Nuvola.
 *
 * La bacheca sindacale ha le sue sottosezioni (comunicazioni sindacali,
 * indizione scioperi, assemblee, elezioni RSU), ma sul sito vanno tutte con lo
 * stesso argomento: la pagina «Bacheca sindacale» raccoglie ciò che ha quel
 * termine. Ogni documento diventa una Notizia pubblicata, non promossa in
 * prima pagina (sono tante), con i file in un paragrafo «Allegati». Si
 * spubblica dopo gli anni indicati nelle impostazioni, con Scheduler.
 *
 * La bacheca non ha un feed: si legge la pagina pubblica, come quelle dei
 * finanziamenti. I documenti importati si ricordano nella stessa raccolta
 * delle circolari (IMPORTATE), così li vede anche completaAllegati().
 */
class ImportaSindacale extends ImportaCircolari {

  /**
   * Prefissi che la PEC mette davanti all'oggetto e che sul sito non servono.
   */
  const PREFISSI = '/^(?:\s*(?:POSTA CERTIFICATA|ANOMALIA MESSAGGIO|FWD?|I|R|RE)\s*:\s*)+/iu';

  /**
   * Importa i documenti nuovi della bacheca sindacale.
   *
   * @param bool $prova
   *   TRUE per dire solo cosa si farebbe, senza scaricare né salvare.
   *
   * @return array<int, array<string, string>>
   *   Una riga per documento dalla data di partenza in poi.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   *   Se mancano impostazioni o termini, o la bacheca non si legge.
   */
  public function importaSindacale(bool $prova = FALSE): array {
    $config = $this->configFactory->get('gephyra_nuvola.settings');
    $codice = $this->feedCircolari->codice();
    if ($codice === '') {
      throw new GephyraException((string) $this->t('Nelle impostazioni di Nuvola manca il codice meccanografico della scuola.'));
    }
    $numero = (int) $config->get('sindacale_bacheca');
    if ($numero <= 0) {
      throw new GephyraException((string) $this->t('Nelle impostazioni di Nuvola manca il numero della bacheca sindacale.'));
    }
    $termini = [];
    foreach (['argomento' => ['argomenti', 'sindacale_argomento'], 'tipologia' => ['tipologia_notizie', 'sindacale_tipologia']] as $chiave => [$vocabolario, $impostazione]) {
      $nome = (string) $config->get($impostazione);
      $termini[$chiave] = $this->termine($vocabolario, $nome);
      if ($termini[$chiave] === NULL) {
        throw new GephyraException((string) $this->t('Nel vocabolario «@vocabolario» manca il termine «@nome» indicato nelle impostazioni di Nuvola.', ['@vocabolario' => $vocabolario, '@nome' => $nome]));
      }
    }
    $dal = $this->data((string) $config->get('sindacale_dal'));
    $anni = max(0, (int) $config->get('sindacale_anni'));
    if ($anni && !$prova && !$this->spubblicazioneProgrammabile()) {
      $this->logger->warning('Bacheca sindacale da Nuvola: spubblicazione non programmata, perché Scheduler non è attivo o non è abilitato a spubblicare le notizie.');
    }

    $importate = $this->keyValue->get(self::IMPORTATE);
    $righe = [];
    foreach ($this->leggiBacheca($codice, $numero)['documenti'] as $documento) {
      if (!$documento['data'] || ($dal && $documento['data'] < $dal)) {
        continue;
      }
      $titolo = $this->titoloSindacale($documento['oggetto']);
      $scadenza = $anni && $this->spubblicazioneProgrammabile() ? $documento['data']->modify('+' . $anni . ' years') : NULL;
      $riga = [
        'guid' => $documento['guid'],
        'data' => $documento['data']->format('d/m/Y'),
        'sezione' => $this->maiuscolaIniziale($documento['percorso']),
        'titolo' => $titolo,
        'allegati' => '',
        'scadenza' => $scadenza?->format('d/m/Y') ?? '',
        'esito' => '',
        'nid' => '',
      ];
      if ($importate->has($documento['guid'])) {
        $righe[] = ['esito' => (string) $this->t('già importata'), 'nid' => (string) $importate->get($documento['guid'])] + $riga;
        continue;
      }
      if ($prova) {
        $righe[] = ['esito' => (string) $this->t('da importare')] + $riga;
        continue;
      }
      try {
        $righe[] = $this->notiziaSindacale($documento, $titolo, $scadenza, $termini) + $riga;
      }
      catch (GephyraException $e) {
        // Non si ricorda: si riprova al prossimo giro.
        $this->logger->error('Documento Nuvola @guid della bacheca sindacale non importato: @errore', ['@guid' => $documento['guid'], '@errore' => $e->getMessage()]);
        $righe[] = ['esito' => (string) $this->t('errore: @errore', ['@errore' => $e->getMessage()])] + $riga;
      }
    }
    return $righe;
  }

  /**
   * Crea la Notizia di un documento.
   *
   * @return array<string, string>
   *   Allegati, esito e nid per la riga del resoconto.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   */
  protected function notiziaSindacale(array $documento, string $titolo, ?\DateTimeImmutable $scadenza, array $termini): array {
    $config = $this->configFactory->get('gephyra_nuvola.settings');
    $autore = (int) ($config->get('sindacale_autore') ?: 1);
    $allegati = $this->documento($documento['link'])['allegati'];
    if (!$allegati) {
      $this->logger->warning('Documento Nuvola @guid «@titolo» della bacheca sindacale: nessun allegato trovato.', ['@guid' => $documento['guid'], '@titolo' => $titolo]);
    }
    $file = [];
    try {
      $file = $this->salvaAllegati($allegati, $autore, 'paragraph.attachments.field_file');
      $paragrafi = [];
      if ($file) {
        $paragrafi[] = $this->entityTypeManager->getStorage('paragraph')->create([
          'type' => 'attachments',
          'field_title' => (string) $this->t('Allegati'),
          'field_file' => array_map(fn($f) => ['target_id' => $f->id(), 'display' => 1, 'description' => $this->descrizioneFile($f->getFilename())], $file),
          'field_settings' => $this->entityTypeManager->getStorage('paragraph')->create(['type' => 'settings']),
        ]);
      }
      $quando = $documento['data']->getTimestamp();
      $notizia = $this->entityTypeManager->getStorage('node')->create([
        'type' => 'article',
        'title' => mb_substr($titolo, 0, 255),
        'uid' => $autore,
        'status' => 1,
        'promote' => 0,
        'created' => $quando,
        'changed' => $quando,
        'body' => [
          'value' => '<p>' . Html::escape((string) $config->get('sindacale_testo')) . '</p>',
          'format' => filter_default_format($this->entityTypeManager->getStorage('user')->load($autore)),
        ],
        'field_abstract' => $titolo,
        'field_argomenti' => $termini['argomento'],
        'field_tipologia_notizia' => $termini['tipologia'],
        'field_extra_info' => $paragrafi,
        'unpublish_on' => $scadenza?->getTimestamp(),
      ]);
      $notizia->setRevisionLogMessage('Importata da Nuvola (documento ' . $documento['guid'] . ', bacheca sindacale).');
      $notizia->save();
    }
    catch (\Exception $e) {
      foreach ($file as $f) {
        $f->delete();
      }
      throw $e instanceof GephyraException ? $e : new GephyraException($e->getMessage(), 0, $e);
    }
    $this->keyValue->get(self::IMPORTATE)->set($documento['guid'], (int) $notizia->id());
    $this->logger->notice('Importata da Nuvola la notizia sindacale «@titolo» (nodo @nid).', ['@titolo' => $titolo, '@nid' => $notizia->id()]);
    return [
      'allegati' => (string) count($file),
      'esito' => (string) $this->t('importata'),
      'nid' => (string) $notizia->id(),
    ];
  }

  /**
   * Il titolo: senza i prefissi della PEC, con la sola iniziale maiuscola.
   */
  protected function titoloSindacale(string $oggetto): string {
    $pulito = trim(preg_replace(self::PREFISSI, '', $oggetto));
    return $this->maiuscolaIniziale($pulito !== '' ? $pulito : $oggetto);
  }

}
