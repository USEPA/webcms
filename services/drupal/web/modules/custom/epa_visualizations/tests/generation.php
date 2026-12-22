<?php

/**
 * @file
 * Exercise both generation contracts with local mock responses in DDEV.
 */

use Drupal\epa_visualizations\Controller\GenerationController;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;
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

// Exercise the original application's direct, job-specific service contract.
$mock = new MockHandler([
  new Response(200, [], json_encode(['sessionID' => $id])),
  new Response(200, [], '{"status":"Done"}'),
  new Response(200, [], $solid),
  new Response(200, [], ''),
]);
$direct = new GenerationController(new Client(['handler' => HandlerStack::create($mock)]), \Drupal::service('flood'), new NullLogger(), TRUE);
$request = Request::create('/epa-visualizations/generate/status', 'GET', ['id' => $id]);
$request->setSession($session);
try {
  $direct->request('status', $request);
  throw new RuntimeException('Proxy job forwarded to the direct service.');
}
catch (AccessDeniedHttpException) {
  $check(count($mock) === 4, 'Changing services isolates existing jobs before network access.');
}
$base = 'https://iris5.hesc.epa.gov/lung/3DMorpher/gen/';
$create = Request::create('/epa-visualizations/generate/create', 'POST', ['h' => '1.8', 'w' => '70']);
$create->setSession($session);
$direct->request('create', $create);
$check((string) $mock->getLastRequest()->getUri() === $base . 'create_airways?h=1.8&w=70', 'Direct creation sends metric inputs.');
$direct->request('status', $request);
$check((string) $mock->getLastRequest()->getUri() === $base . 'status?id=' . $id, 'Direct status uses the original job ID.');
$response = $direct->request('model', $request);
$check((string) $mock->getLastRequest()->getUri() === $base . 'send_obj?id=' . $id, 'Direct download requests only this job.');
ob_start();
$response->sendContent();
$check(ob_get_clean() === $solid, 'Direct download streams validated STL unchanged.');
$check($direct->request('model', $request)->getStatusCode() === 502, 'Empty direct output fails without a shared fallback.');
