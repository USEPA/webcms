<?php

/**
 * @file
 * Run on a disposable DDEV site with epa_visualizations_migrate enabled.
 */

use Drupal\epa_visualizations\Controller\GenerationController;
use Drupal\epa_visualizations_migrate\Drush\Commands\LegacyCommands;
use Drupal\layout_builder\Field\LayoutSectionItemList;
use Drupal\node\Entity\Node;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

if (getenv('IS_DDEV_PROJECT') !== 'true') {
  throw new RuntimeException('Run only in the local DDEV test environment.');
}
$check = static function (bool $result, string $message): void {
  if (!$result) {
    throw new RuntimeException($message);
  }
  print 'PASS: ' . $message . PHP_EOL;
};
$output = new BufferedOutput();
$commands = LegacyCommands::create(\Drupal::getContainer());
$commands->setOutput($output);
$node = NULL;
$manifest = tempnam(sys_get_temp_dir(), 'epa-migrate-');
try {
  $legacy = '<p>Keep this introduction.</p><script src="/legacy/drupal-lung-model.js"></script>';
  $node = Node::create([
    'type' => 'page',
    'title' => 'Temporary migration verification',
    'uid' => 1,
    'field_page_head' => $legacy,
    'field_description' => 'Keep this introduction.',
  ]);
  $node->save();
  $id = $node->id();
  $revision = $node->getRevisionId();
  $records = [
    [
      'nid' => $id,
      'langcode' => $node->language()->getId(),
      'fields' => [
        [
          'name' => 'field_page_head',
          'sha256' => hash('sha256', $legacy),
          'value' => '',
        ],
      ],
    ],
  ];
  file_put_contents($manifest, json_encode($records));
  $commands->audit(['current-only' => TRUE]);
  $check(str_contains($output->fetch(), '"sha256"'), 'Audit finds legacy executable markup.');
  $commands->migrate($manifest);
  \Drupal::entityTypeManager()->getStorage('node')->resetCache([$id]);
  $node = Node::load($id);
  $check($node->getRevisionId() === $revision && $node->field_page_head->value === $legacy, 'Dry run preserves code field and revision.');
  $commands->migrate($manifest, ['apply' => TRUE]);
  \Drupal::entityTypeManager()->getStorage('node')->resetCache([$id]);
  $node = Node::load($id);
  $check($node->field_page_head->isEmpty() && $node->field_description->value === 'Keep this introduction.', 'Apply clears Javascript and preserves surrounding content.');
  $check($node->getRevisionId() !== $revision, 'Apply creates a new revision.');
  $layout = $node->get('layout_builder__layout');
  if (!$layout instanceof LayoutSectionItemList) {
    throw new RuntimeException('Expected the real Page layout field.');
  }
  $sections = $layout->getSections();
  $components = end($sections)->getComponents();
  $check(reset($components)->getPluginId() === 'epa_visualizations_respiratory', 'Apply appends the real respiratory block.');
  $commands->audit(['current-only' => TRUE]);
  $check($output->fetch() !== '', 'Migration emits a reviewable receipt.');
  $commands->audit();
  $check(str_contains($output->fetch(), hash('sha256', $legacy)), 'Historical executable revision remains explicitly detectable.');
  try {
    $commands->migrate($manifest, ['apply' => TRUE]);
    throw new RuntimeException('Stale manifest was accepted.');
  }
  catch (InvalidArgumentException) {
    $check(TRUE, 'Stale manifests cannot overwrite changed content.');
  }
}
finally {
  $node?->delete();
  unlink($manifest);
}

$session = new Session(new MockArraySessionStorage());
$id = str_repeat('a', 64);
$facet = "facet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\n";
$solid = "solid test\n" . $facet . "endsolid test\n";
$mock = new MockHandler([
  new Response(200, [], json_encode(['sessionID' => $id])),
  new Response(200, [], '{"status":"Done"}'),
  new Response(200, [], ''),
  new Response(200, [], "solid test\n" . $facet . "facet normal 0 0 1\nendsolid test\n"),
  new Response(200, [], $solid . $solid),
]);
$controller = new GenerationController(new Client(['handler' => HandlerStack::create($mock)]), \Drupal::service('flood'), new NullLogger());
$request = Request::create('/epa-visualizations/generate/create', 'POST', ['h' => '1.8', 'w' => '70']);
$request->setSession($session);
$response = $controller->request('create', $request);
$check($response->getStatusCode() === 200 && isset($session->get('epa_visualizations_jobs')[$id]), 'Generation jobs are owned by the browser session.');
$request = Request::create('/epa-visualizations/generate/status', 'GET', ['id' => $id]);
$request->setSession($session);
$response = $controller->request('status', $request);
$check($response->getContent() === '{"status":"Done"}', 'EPA status response passes through the fixed proxy.');
$response = $controller->request('model', $request);
$check($response->getStatusCode() === 502, 'Empty EPA download fails closed.');
$check($controller->request('model', $request)->getStatusCode() === 502, 'Incomplete trailing facets fail closed.');
$response = $controller->request('model', $request);
ob_start();
$response->sendContent();
$check(ob_get_clean() === $solid . $solid, 'Multiple complete solids stream unchanged.');
$request->setSession(new Session(new MockArraySessionStorage()));
try {
  $controller->request('status', $request);
  throw new RuntimeException('Cross-session access was accepted.');
}
catch (AccessDeniedHttpException) {
  $check(TRUE, 'Another browser session cannot read the job.');
}
try {
  $controller->request('create', $request);
  throw new RuntimeException('GET generation was accepted.');
}
catch (MethodNotAllowedHttpException) {
  $check(TRUE, 'Generation requires POST.');
}
$request = Request::create('/epa-visualizations/generate/create', 'POST', ['h' => 'INF', 'w' => '70']);
$request->setSession($session);
try {
  $controller->request('create', $request);
  throw new RuntimeException('Invalid dimensions were accepted.');
}
catch (BadRequestHttpException) {
  $check(TRUE, 'Nonfinite dimensions are rejected.');
}
