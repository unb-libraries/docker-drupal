<?php

/**
 * @file
 * The shadow build of jobs.d/reindex.sh (--rebuild, --finish), run with drush php:script.
 *
 *   drush php:script /scripts/searchApiRebuild.php -- <operation> [argument ...]
 *
 * A shadow build indexes every item of the site's Solr indexes into a second, empty core while
 * search keeps answering from the live one. The operator then swaps the cores in Solr, and
 * --finish brings the new live core up to date.
 *
 * Operations:
 *   begin suffix=S host=H   Starts a build into the core each Solr server uses plus S, on host H
 *                           when H is set. Every target must answer, be empty and differ from its
 *                           live core. Prints the indexes it builds.
 *   resume suffix=S host=H  Continues the stopped build with the same target.
 *   step [batch]            Indexes the next items into the target, at most 10 batches or half of
 *                           memory_limit, and prints "more" or "done".
 *   catchup <to> [batch]    Indexes again the items the trackers mark changed since the build
 *                           began, less ten minutes: <to> is "shadow" (the target) or "live".
 *                           Prints "more" or "done".
 *   counts                  One line per Solr server: its live core and target core with their
 *                           document counts.
 *   purge                   Deletes from each live core the documents of items its datasources no
 *                           longer list. Refuses unless a build completed.
 *   endpoints-reset         Forgets what search_api_solr recorded about each Solr endpoint (its
 *                           version among it), so the next request reads it again from the
 *                           server now behind the same host and core.
 *   started                 The build's start time, or nothing.
 *   clear                   Forgets the build.
 *
 * The build runs search_api's own pipeline (alter hooks, processors, the Solr backend) on a copy
 * of each index that only this process holds. The copy's server is an unsaved Server entity with
 * the live one's configuration, the target core and host, and its own ID, so pending tasks of the
 * live server are never run against the target. The copy's tracker belongs to a stand-in index
 * ID, and the default tracker scopes every statement by index ID, so the build changes no row of
 * the live trackers: cron and the web pods go on indexing into the live core meanwhile.
 *
 * Items come from each datasource's own listing, so the build is complete whatever state the
 * live trackers are in. Document IDs depend on the site hash and the index, never on the server,
 * so the target's documents carry the IDs the live core's do.
 */

declare(strict_types=1);

use Drupal\search_api\Entity\Server;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\ServerInterface;
use Drupal\search_api\Utility\Utility;
use Drupal\search_api_solr\SolrBackendInterface;

const REBUILD_STATE = 'drupal_job.rebuild';
const REBUILD_ID_SUFFIX = '__rebuild';
const REBUILD_MAX_BATCHES = 10;
const REBUILD_MARGIN = 600;
const REBUILD_PURGE_ROWS = 5000;
const REBUILD_DELETE_CHUNK = 500;

/**
 * Prints a message on stderr and ends the script with status 1.
 */
function rebuild_fail(string $message): never {
  fwrite(STDERR, $message . PHP_EOL);
  exit(1);
}

/**
 * The indexes to build: enabled, writable, on an enabled Solr server.
 *
 * Indexes on other backends have no core to build beside the live one, and are left alone.
 *
 * @return \Drupal\search_api\IndexInterface[]
 *   The indexes, keyed by ID.
 */
function rebuild_indexes(): array {
  $indexes = [];
  $storage = \Drupal::entityTypeManager()->getStorage('search_api_index');
  foreach ($storage->loadMultiple() as $id => $index) {
    assert($index instanceof IndexInterface);
    $server = $index->getServerInstanceIfAvailable();
    if ($index->status() && !$index->isReadOnly() && $server && $server->status()
      && $server->getBackend() instanceof SolrBackendInterface) {
      $indexes[$id] = $index;
    }
  }
  ksort($indexes);
  return $indexes;
}

/**
 * The build's state, or NULL.
 */
function rebuild_state(): ?array {
  return \Drupal::state()->get(REBUILD_STATE);
}

/**
 * Saves the build's state.
 */
function rebuild_save(array $state): void {
  \Drupal::state()->set(REBUILD_STATE, $state);
}

/**
 * The build's state; ends the script when there is none.
 */
function rebuild_require(): array {
  return rebuild_state() ?? rebuild_fail('No shadow build: run the reindex with --rebuild first');
}

/**
 * The target from "suffix=S" and "host=H" arguments.
 */
function rebuild_target(array $arguments): array {
  $target = ['suffix' => NULL, 'host' => NULL];
  foreach ($arguments as $argument) {
    [$key, $value] = array_pad(explode('=', $argument, 2), 2, NULL);
    if (!array_key_exists($key, $target) || $value === NULL) {
      rebuild_fail("Unknown argument '$argument'");
    }
    $target[$key] = $value;
  }
  if ($target['suffix'] === NULL || $target['host'] === NULL) {
    rebuild_fail('The target needs suffix=S and host=H, either of them empty');
  }
  if (!preg_match('/^[A-Za-z0-9._-]*$/', $target['suffix'])
    || !preg_match('/^[A-Za-z0-9.-]*$/', $target['host'])) {
    rebuild_fail('The suffix and host take letters, digits, ".", "-" and, in the suffix, "_"');
  }
  return $target;
}

/**
 * The unsaved stand-in for a Solr server, pointed at the target core.
 */
function rebuild_server(ServerInterface $live, array $target): ServerInterface {
  $config = $live->getBackendConfig();
  if (!isset($config['connector_config']['core'])) {
    rebuild_fail(sprintf("Server %s's Solr connector has no core; a shadow build needs a standalone core", $live->id()));
  }
  $config['connector_config']['core'] .= $target['suffix'];
  if ($target['host'] !== '') {
    $config['connector_config']['host'] = $target['host'];
  }
  $server = Server::create([
    'id' => $live->id() . REBUILD_ID_SUFFIX,
    'name' => $live->label(),
    'backend' => $live->getBackendId(),
    'backend_config' => $config,
    'status' => TRUE,
  ]);
  assert($server instanceof ServerInterface);
  return $server;
}

/**
 * The copy of an index that indexes into the target and leaves the live tracker alone.
 */
function rebuild_copy(IndexInterface $index, array $target): IndexInterface {
  static $copies = [];
  $key = $index->id() . '|' . $target['suffix'] . '|' . $target['host'];
  if (isset($copies[$key])) {
    return $copies[$key];
  }
  if ($index->getTrackerId() !== 'default') {
    rebuild_fail(sprintf("Index %s uses the tracker '%s'; a shadow build supports the default tracker only", $index->id(), $index->getTrackerId()));
  }
  $standin = clone $index;
  $standin->set('id', $index->id() . REBUILD_ID_SUFFIX);
  $tracker = \Drupal::service('search_api.plugin_helper')
    ->createTrackerPlugin($standin, 'default', $index->getTrackerInstance()->getConfiguration());

  $copy = clone $index;
  $copy->setServer(rebuild_server($index->getServerInstance(), $target));
  $copy->setTracker($tracker);
  return $copies[$key] = $copy;
}

/**
 * A Solr server's core, for messages.
 */
function rebuild_core(ServerInterface $server): string {
  $backend = $server->getBackend();
  assert($backend instanceof SolrBackendInterface);
  $config = $backend->getSolrConnector()->getConfiguration();
  return sprintf('%s:%s/%s', $config['host'] ?? '?', $config['port'] ?? '?', $config['core'] ?? '?');
}

/**
 * The number of documents in a Solr server's core.
 */
function rebuild_count(ServerInterface $server): int {
  $backend = $server->getBackend();
  assert($backend instanceof SolrBackendInterface);
  $connector = $backend->getSolrConnector();
  $query = $connector->getSelectQuery();
  $query->setQuery('*:*');
  $query->setRows(0);
  return (int) $connector->execute($query)->getNumFound();
}

/**
 * Commits a Solr server's core, so a count sees every document sent to it.
 *
 * search_api_solr sends documents with commitWithin, so they become visible up to a second after
 * the request that indexed them.
 */
function rebuild_commit(ServerInterface $server): void {
  $backend = $server->getBackend();
  assert($backend instanceof SolrBackendInterface);
  $connector = $backend->getSolrConnector();
  $update = $connector->getUpdateQuery();
  $update->addCommit();
  $connector->update($update);
}

/**
 * The live and target server of each Solr server the indexes use, keyed by server ID.
 *
 * @return array<string, array{0: \Drupal\search_api\ServerInterface, 1: \Drupal\search_api\ServerInterface}>
 *   The pairs.
 */
function rebuild_server_pairs(array $target): array {
  $pairs = [];
  foreach (rebuild_indexes() as $index) {
    $live = $index->getServerInstance();
    $pairs[$live->id()] ??= [$live, rebuild_server($live, $target)];
  }
  return $pairs;
}

/**
 * Ends the script unless every target core differs from its live core and answers.
 *
 * @return array<string, int>
 *   Each target core's document count, keyed by server ID.
 */
function rebuild_check_targets(array $target): array {
  $counts = [];
  foreach (rebuild_server_pairs($target) as $id => [$live, $shadow]) {
    if (rebuild_core($live) === rebuild_core($shadow)) {
      rebuild_fail(sprintf('Server %s: the target %s is its live core; set a suffix or another host', $id, rebuild_core($live)));
    }
    try {
      $counts[$id] = rebuild_count($shadow);
    }
    catch (\Exception $e) {
      rebuild_fail(sprintf('Server %s: the target %s does not answer: %s', $id, rebuild_core($shadow), $e->getMessage()));
    }
  }
  return $counts;
}

/**
 * The items per batch: the argument, or the index's cron batch size.
 */
function rebuild_batch(IndexInterface $index, string $argument): int {
  if ($argument !== '') {
    if (!ctype_digit($argument) || (int) $argument < 1) {
      rebuild_fail('The batch size must be a positive number');
    }
    return (int) $argument;
  }
  $limit = (int) $index->getOption('cron_limit', 50);
  return $limit > 0 ? $limit : 50;
}

/**
 * Whether this process has used half of memory_limit.
 */
function rebuild_memory_spent(): bool {
  $limit = ini_get('memory_limit');
  if ($limit === FALSE || $limit === '' || $limit === '-1') {
    return FALSE;
  }
  $units = ['k' => 1 << 10, 'm' => 1 << 20, 'g' => 1 << 30];
  $bytes = (int) $limit * ($units[strtolower(substr($limit, -1))] ?? 1);
  return memory_get_usage(TRUE) > $bytes / 2;
}

/**
 * Indexes items on an index, in batches.
 *
 * @return int
 *   The number of items search_api reports as processed.
 */
function rebuild_index_items(IndexInterface $index, array $item_ids, int $batch): int {
  $done = 0;
  foreach (array_chunk($item_ids, $batch) as $chunk) {
    $objects = $index->loadItemsMultiple($chunk);
    if ($objects) {
      $done += count($index->indexSpecificItems($objects));
    }
  }
  return $done;
}

/**
 * Starts the cursor at the first page of the first datasource at or after an index.
 */
function rebuild_cursor(array $index_ids, int $from): ?array {
  $indexes = rebuild_indexes();
  for ($i = $from; $i < count($index_ids); $i++) {
    $index = $indexes[$index_ids[$i]] ?? NULL;
    $datasources = $index ? $index->getDatasourceIds() : [];
    if ($datasources) {
      return ['index' => $i, 'datasource' => $datasources[0], 'page' => 0];
    }
  }
  return NULL;
}

/**
 * The next datasource of the cursor's index, or the first of the next index.
 */
function rebuild_next_datasource(array $index_ids, array $cursor, IndexInterface $index): ?array {
  $datasources = $index->getDatasourceIds();
  $at = array_search($cursor['datasource'], $datasources, TRUE);
  if ($at !== FALSE && isset($datasources[$at + 1])) {
    return ['index' => $cursor['index'], 'datasource' => $datasources[$at + 1], 'page' => 0];
  }
  return rebuild_cursor($index_ids, $cursor['index'] + 1);
}

/**
 * One step of the build: whole pages of item IDs, indexed into the target.
 *
 * The cursor moves only past pages whose items were all indexed, so a stopped build resumes at
 * the first page it had not finished.
 */
function rebuild_step(array $state, string $batch_argument): void {
  $batches = 0;
  $indexed = 0;
  while ($state['cursor'] !== NULL && $batches < REBUILD_MAX_BATCHES && !rebuild_memory_spent()) {
    $cursor = $state['cursor'];
    $index = rebuild_indexes()[$state['indexes'][$cursor['index']]] ?? NULL;
    if (!$index) {
      rebuild_fail(sprintf('Index %s is gone or disabled; clear the build and start again', $state['indexes'][$cursor['index']]));
    }
    $batch = rebuild_batch($index, $batch_argument);
    $datasource = $index->getDatasource($cursor['datasource']);

    // Collect whole pages until a batch is full or the datasource ends.
    $ids = [];
    $page = $cursor['page'];
    $ended = FALSE;
    while (count($ids) < $batch) {
      $raw = $datasource->getItemIds($page);
      if ($raw === NULL) {
        $ended = TRUE;
        break;
      }
      foreach ($raw as $raw_id) {
        $ids[] = Utility::createCombinedId($cursor['datasource'], (string) $raw_id);
      }
      $page++;
    }

    if ($ids) {
      $indexed += rebuild_index_items(rebuild_copy($index, $state['target']), $ids, $batch);
      $batches += (int) ceil(count($ids) / $batch);
    }
    $state['cursor'] = $ended
      ? rebuild_next_datasource($state['indexes'], $cursor, $index)
      : ['page' => $page] + $cursor;
    rebuild_save($state);
  }

  if ($state['cursor'] === NULL) {
    $state['built'] = TRUE;
    rebuild_save($state);
    printf("done %d\n", $indexed);
    return;
  }
  printf("more %d\n", $indexed);
}

/**
 * One step of a catch-up: items the tracker marks changed since the build began.
 *
 * The tracker's table is read only. The catch-up walks it by item ID, so each step resumes after
 * the last item the previous one indexed.
 */
function rebuild_catchup(array $state, string $to, string $batch_argument): void {
  $since = $state['start'] - REBUILD_MARGIN;
  $progress = $state['catchup'][$to] ?? ['index' => 0, 'after' => ''];
  $batches = 0;
  $indexed = 0;
  $indexes = rebuild_indexes();

  while ($progress['index'] < count($state['indexes']) && $batches < REBUILD_MAX_BATCHES && !rebuild_memory_spent()) {
    $id = $state['indexes'][$progress['index']];
    $index = $indexes[$id] ?? rebuild_fail("Index $id is gone or disabled");
    $batch = rebuild_batch($index, $batch_argument);
    $item_ids = \Drupal::database()->select('search_api_item', 'i')
      ->fields('i', ['item_id'])
      ->condition('index_id', $id)
      ->condition('changed', $since, '>=')
      ->condition('item_id', $progress['after'], '>')
      ->orderBy('item_id')
      ->range(0, $batch)
      ->execute()
      ->fetchCol();

    if (!$item_ids) {
      $progress = ['index' => $progress['index'] + 1, 'after' => ''];
    }
    else {
      $into = $to === 'shadow' ? rebuild_copy($index, $state['target']) : $index;
      $indexed += rebuild_index_items($into, $item_ids, $batch);
      $batches++;
      $progress['after'] = end($item_ids);
    }
    $state['catchup'][$to] = $progress;
    rebuild_save($state);
  }

  printf("%s %d\n", $progress['index'] < count($state['indexes']) ? 'more' : 'done', $indexed);
}

/**
 * Deletes from an index's live core the documents of items its datasources no longer list.
 *
 * Solr is read first: an item created after that read is not in the list, so it cannot be
 * deleted by mistake. Only documents of this index and this site hash are considered.
 */
function rebuild_purge(IndexInterface $index): void {
  $server = $index->getServerInstance();
  $backend = $server->getBackend();
  assert($backend instanceof SolrBackendInterface);
  $index_id = $backend->getTargetedIndexId($index);
  $hash = $backend->getTargetedSiteHash($index);
  $prefix = "$hash-$index_id-";
  $connector = $backend->getSolrConnector();

  $in_solr = [];
  $mark = '*';
  do {
    $query = $connector->getSelectQuery();
    $helper = $query->getHelper();
    $query->setQuery('*:*');
    $query->createFilterQuery('rebuild')->setQuery(sprintf('+index_id:%s +hash:%s', $helper->escapePhrase($index_id), $helper->escapePhrase($hash)));
    $query->setFields(['id']);
    $query->addSort('id', 'asc');
    $query->setRows(REBUILD_PURGE_ROWS);
    $query->setCursorMark($mark);
    $result = $connector->execute($query);
    foreach ($result as $document) {
      $solr_id = (string) $document->id;
      if (str_starts_with($solr_id, $prefix)) {
        $in_solr[substr($solr_id, strlen($prefix))] = TRUE;
      }
    }
    $previous = $mark;
    $mark = (string) $result->getNextCursorMark();
  } while ($mark !== '' && $mark !== $previous);
  $documents = count($in_solr);

  foreach ($index->getDatasourceIds() as $datasource_id) {
    $datasource = $index->getDatasource($datasource_id);
    for ($page = 0; ($raw = $datasource->getItemIds($page)) !== NULL; $page++) {
      foreach ($raw as $raw_id) {
        unset($in_solr[Utility::createCombinedId($datasource_id, (string) $raw_id)]);
      }
    }
  }

  $gone = array_map('strval', array_keys($in_solr));
  foreach (array_chunk($gone, REBUILD_DELETE_CHUNK) as $chunk) {
    $server->deleteItems($index, $chunk);
  }
  printf("Purged %s (%s): %d documents, %d of items that no longer exist\n", $index->id(), rebuild_core($server), $documents, count($gone));
}

$operation = $extra[0] ?? '';
$arguments = array_slice($extra ?? [], 1);

switch ($operation) {
  case 'begin':
    $target = rebuild_target($arguments);
    $state = rebuild_state();
    if ($state !== NULL) {
      rebuild_fail(sprintf("A shadow build began at %s (suffix '%s', host '%s'): continue it with --rebuild --resume, or forget it with --forget",
        gmdate('Y-m-d H:i:s \U\T\C', $state['start']), $state['target']['suffix'], $state['target']['host']));
    }
    $indexes = rebuild_indexes();
    if (!$indexes) {
      rebuild_fail('No enabled, writable index on an enabled Solr server; nothing to build');
    }
    foreach ($indexes as $index) {
      rebuild_copy($index, $target);
    }
    foreach (rebuild_check_targets($target) as $id => $count) {
      if ($count > 0) {
        rebuild_fail(sprintf('Server %s: the target %s holds %d documents; a build needs an empty core',
          $id, rebuild_core(rebuild_server_pairs($target)[$id][1]), $count));
      }
    }
    $ids = array_keys($indexes);
    rebuild_save([
      'target' => $target,
      'start' => \Drupal::time()->getCurrentTime(),
      'indexes' => $ids,
      'cursor' => rebuild_cursor($ids, 0),
      'built' => FALSE,
      'catchup' => [],
    ]);
    print(implode("\n", $ids) . "\n");
    break;

  case 'resume':
    $target = rebuild_target($arguments);
    $state = rebuild_require();
    if ($state['target'] !== $target) {
      rebuild_fail(sprintf("The stopped build's target is suffix '%s', host '%s'", $state['target']['suffix'], $state['target']['host']));
    }
    rebuild_check_targets($target);
    print(implode("\n", $state['indexes']) . "\n");
    break;

  case 'step':
    rebuild_step(rebuild_require(), $arguments[0] ?? '');
    break;

  case 'catchup':
    $to = $arguments[0] ?? '';
    if ($to !== 'shadow' && $to !== 'live') {
      rebuild_fail('catchup needs "shadow" or "live"');
    }
    $state = rebuild_require();
    if (!$state['built']) {
      rebuild_fail('The build has not finished: continue it with --rebuild --resume');
    }
    rebuild_catchup($state, $to, $arguments[1] ?? '');
    break;

  case 'counts':
    $state = rebuild_require();
    foreach (rebuild_server_pairs($state['target']) as $id => [$live, $shadow]) {
      rebuild_commit($shadow);
      printf("%s: live %s %d, target %s %d\n", $id, rebuild_core($live), rebuild_count($live), rebuild_core($shadow), rebuild_count($shadow));
    }
    break;

  case 'purge':
    $state = rebuild_require();
    if (!$state['built']) {
      rebuild_fail('Not purging: the build has not finished');
    }
    $indexes = rebuild_indexes();
    foreach ($state['indexes'] as $id) {
      rebuild_purge($indexes[$id] ?? rebuild_fail("Index $id is gone or disabled"));
    }
    break;

  case 'endpoints-reset':
    // search_api_solr keeps each endpoint's system info, Solr version included, in state for
    // good; after the servers move to another Solr, it would go on reporting the old one.
    \Drupal::state()->delete('search_api_solr.endpoint.data');
    break;

  case 'started':
    $state = rebuild_state();
    if ($state !== NULL) {
      print($state['start'] . "\n");
    }
    break;

  case 'clear':
    \Drupal::state()->delete(REBUILD_STATE);
    break;

  default:
    rebuild_fail("Unknown operation '$operation'");
}
