<?php

/**
 * @file
 * The Drupal side of jobs.d/reindex.sh, run with drush php:script.
 *
 *   drush php:script /scripts/searchApiReindex.php -- <operation> [argument]
 *
 * Operations:
 *   enabled          "yes" when the search_api module is enabled, otherwise "no".
 *   indexes          The indexes to reindex, one ID per line: enabled, writable, and on an
 *                    enabled server.
 *   remaining <id>   The number of items the index still has to index.
 *   counts           One line per Solr core the indexes use: the server ID, the core and its
 *                    document count.
 *   wipe             Deletes every document in those Solr cores, and clears the indexes on any
 *                    other backend.
 *   purge <epoch>    Deletes the documents in those Solr cores that were indexed before the given
 *                    Unix time, then prints the counts.
 *   start-get        The reindex's recorded start time, or nothing.
 *   start-set <t>    Records the reindex's start time.
 *   start-clear      Forgets it.
 *
 * Solr work goes through each server's own connector, so it uses the server's host, port, path,
 * core and credentials. A Solr core here belongs to one site in one environment: wiping or
 * purging it removes every document in it, including documents left under an old site hash,
 * which search_api's own clear cannot reach.
 */

declare(strict_types=1);

use Drupal\search_api\IndexInterface;
use Drupal\search_api\ServerInterface;
use Drupal\search_api_solr\SolrBackendInterface;

const REINDEX_START_STATE = 'drupal_job.reindex.started';

/**
 * Prints a message on stderr and ends the script with status 1.
 */
function reindex_fail(string $message): never {
  fwrite(STDERR, $message . PHP_EOL);
  exit(1);
}

/**
 * The indexes to reindex: enabled, writable, and on an enabled server.
 *
 * @return \Drupal\search_api\IndexInterface[]
 *   The indexes, keyed by ID.
 */
function reindex_indexes(): array {
  $indexes = [];
  $storage = \Drupal::entityTypeManager()->getStorage('search_api_index');
  foreach ($storage->loadMultiple() as $id => $index) {
    assert($index instanceof IndexInterface);
    $server = $index->getServerInstanceIfAvailable();
    if ($index->status() && !$index->isReadOnly() && $server && $server->status()) {
      $indexes[$id] = $index;
    }
  }
  ksort($indexes);
  return $indexes;
}

/**
 * The Solr servers the indexes use.
 *
 * @return \Drupal\search_api\ServerInterface[]
 *   The servers, keyed by ID.
 */
function reindex_solr_servers(): array {
  $servers = [];
  foreach (reindex_indexes() as $index) {
    $server = $index->getServerInstance();
    if ($server->getBackend() instanceof SolrBackendInterface) {
      $servers[$server->id()] = $server;
    }
  }
  return $servers;
}

/**
 * The core a Solr server points at, for messages.
 */
function reindex_core(ServerInterface $server): string {
  $backend = $server->getBackend();
  assert($backend instanceof SolrBackendInterface);
  $config = $backend->getSolrConnector()->getConfiguration();
  return sprintf('%s:%s/%s', $config['host'] ?? '?', $config['port'] ?? '?', $config['core'] ?? '?');
}

/**
 * The number of documents in a Solr server's core.
 */
function reindex_count(ServerInterface $server): int {
  $backend = $server->getBackend();
  assert($backend instanceof SolrBackendInterface);
  $connector = $backend->getSolrConnector();
  $query = $connector->getSelectQuery();
  $query->setQuery('*:*');
  $query->setRows(0);
  return (int) $connector->execute($query)->getNumFound();
}

/**
 * Deletes the documents matching a query in a Solr server's core, and commits.
 */
function reindex_delete(ServerInterface $server, string $query): void {
  $backend = $server->getBackend();
  assert($backend instanceof SolrBackendInterface);
  $connector = $backend->getSolrConnector();
  $update = $connector->getUpdateQuery();
  $update->addDeleteQuery($query);
  $update->addCommit();
  $connector->update($update);
}

/**
 * Prints each Solr core's document count.
 */
function reindex_print_counts(): void {
  foreach (reindex_solr_servers() as $id => $server) {
    printf("%s %s %d\n", $id, reindex_core($server), reindex_count($server));
  }
}

$operation = $extra[0] ?? '';
$argument = $extra[1] ?? '';

switch ($operation) {
  case 'enabled':
    print(\Drupal::moduleHandler()->moduleExists('search_api') ? "yes\n" : "no\n");
    break;

  case 'indexes':
    foreach (array_keys(reindex_indexes()) as $id) {
      print($id . "\n");
    }
    break;

  case 'remaining':
    $index = reindex_indexes()[$argument] ?? reindex_fail("No index '$argument' to reindex");
    print($index->getTrackerInstance()->getRemainingItemsCount() . "\n");
    break;

  case 'counts':
    reindex_print_counts();
    break;

  case 'wipe':
    foreach (reindex_solr_servers() as $id => $server) {
      $before = reindex_count($server);
      // Solr turns a delete of *:* into a deletion of the whole index, field metadata included.
      reindex_delete($server, '*:*');
      printf("Wiped %s (%s): %d documents before, %d after\n", $id, reindex_core($server), $before, reindex_count($server));
    }
    foreach (reindex_indexes() as $id => $index) {
      if (!($index->getServerInstance()->getBackend() instanceof SolrBackendInterface)) {
        $index->clear();
        printf("Cleared index %s\n", $id);
      }
    }
    break;

  case 'purge':
    if (!ctype_digit($argument)) {
      reindex_fail('purge needs a Unix time');
    }
    $before = gmdate('Y-m-d\TH:i:s\Z', (int) $argument);
    foreach (reindex_solr_servers() as $id => $server) {
      $count = reindex_count($server);
      // search_api_solr sets "timestamp" to the time of the request that indexed a document, so
      // every document this reindex wrote is newer than its start.
      reindex_delete($server, 'timestamp:[* TO "' . $before . '"}');
      printf("Purged %s (%s): documents indexed before %s, %d documents before, %d after\n", $id, reindex_core($server), $before, $count, reindex_count($server));
    }
    break;

  case 'start-get':
    $start = \Drupal::state()->get(REINDEX_START_STATE);
    if ($start !== NULL) {
      print($start . "\n");
    }
    break;

  case 'start-set':
    if (!ctype_digit($argument)) {
      reindex_fail('start-set needs a Unix time');
    }
    \Drupal::state()->set(REINDEX_START_STATE, (int) $argument);
    break;

  case 'start-clear':
    \Drupal::state()->delete(REINDEX_START_STATE);
    break;

  default:
    reindex_fail("Unknown operation '$operation'");
}
