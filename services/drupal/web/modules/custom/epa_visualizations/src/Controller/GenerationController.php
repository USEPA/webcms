<?php

namespace Drupal\epa_visualizations\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Site\Settings;
use Drupal\epa_visualizations\Mesh;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Utils;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Relays the fixed EPA generation API without exposing an open HTTP proxy.
 */
final class GenerationController extends ControllerBase {

  /**
   * Constructs the generation controller.
   */
  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly FloodInterface $flood,
    private readonly LoggerInterface $logger,
    private readonly bool $direct = FALSE,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('http_client'),
      $container->get('flood'),
      $container->get('logger.factory')->get('epa_visualizations'),
      Settings::get('epa_visualizations_direct', FALSE) === TRUE,
    );
  }

  /**
   * Creates, polls, or downloads a job belonging to this browser session.
   */
  public function request(string $action, Request $request): Response {
    $method = $action === 'create' ? 'POST' : 'GET';
    if ($request->getMethod() !== $method) {
      throw new MethodNotAllowedHttpException([$method]);
    }
    $session = $request->getSession();
    // A change of service must never forward an existing job to another host.
    $jobKey = $this->direct ? 'epa_visualizations_direct_jobs' : 'epa_visualizations_jobs';
    $jobs = $session->get($jobKey, []);
    $query = [];
    if ($action === 'create') {
      $height = filter_var($request->request->get('h'), FILTER_VALIDATE_FLOAT);
      $weight = filter_var($request->request->get('w'), FILTER_VALIDATE_FLOAT);
      // Broad physical bounds reject malformed input without a clinical claim.
      if (!$height || !$weight || $height < 0.5 || $height > 3 || $weight < 5 || $weight > 500) {
        throw new BadRequestHttpException('Invalid metric dimensions.');
      }
      $query = ['h' => $height, 'w' => $weight];
    }
    else {
      $id = $request->query->get('id', '');
      if (!is_string($id) || !preg_match('/^[a-f0-9]{64}$/D', $id) || !isset($jobs[$id]) || $jobs[$id] < time() - 3600) {
        throw new AccessDeniedHttpException();
      }
      $query = [$this->direct || $action === 'model' ? 'id' : 'session' => $id];
    }
    $event = 'epa_visualizations.' . $action;
    $limit = $action === 'create' ? 12 : 300;
    $window = $action === 'create' ? 3600 : 600;
    $identifier = $request->getClientIp();
    if (!$this->flood->isAllowed($event, $limit, $window, $identifier)) {
      throw new TooManyRequestsHttpException($window);
    }
    $this->flood->register($event, $window, $identifier);
    $base = $this->direct ? 'https://iris5.hesc.epa.gov/lung/3DMorpher/gen/' : 'https://3dhrs.epa.gov/proxy/';
    $paths = $this->direct
      ? ['create' => 'create_airways', 'status' => 'status', 'model' => 'send_obj']
      : ['create' => 'create', 'status' => 'status', 'model' => 'fetch'];
    try {
      $upstream = $this->httpClient->request('GET', $base . $paths[$action], [
        'query' => $query,
        'connect_timeout' => 10,
        'timeout' => $action === 'model' ? 120 : 30,
        'allow_redirects' => FALSE,
        'http_errors' => TRUE,
        'stream' => $action === 'model',
        // The legacy servlet sends JSON and STL using text/plain responses.
        'headers' => ['Accept' => '*/*'],
      ]);
      if ($upstream->getStatusCode() !== 200) {
        throw new \UnexpectedValueException();
      }
      if ($action === 'model') {
        $stream = $upstream->getBody();
        // Spool to temporary storage before responding, so a size limit cannot
        // turn a larger scientific dataset into an apparently valid prefix.
        $file = fopen('php://temp/maxmemory:5242880', 'w+b');
        $temporary = Utils::streamFor($file);
        try {
          Utils::copyToStream($stream, $temporary, 128 * 1024 * 1024 + 1);
        }
        finally {
          $stream->close();
        }
        $size = $temporary->getSize();
        if ($size < 84 || $size > 128 * 1024 * 1024) {
          $temporary->close();
          throw new \UnexpectedValueException('The EPA proxy did not return a session-specific model.');
        }
        Mesh::inspect($file, 'stl');
        $temporary->rewind();
        $response = new StreamedResponse(static function () use ($temporary): void {
          try {
            while (!$temporary->eof()) {
              echo $temporary->read(65536);
            }
          }
          finally {
            $temporary->close();
          }
        });
        $response->headers->set('Content-Type', 'model/stl');
        $response->headers->set('Content-Disposition', 'attachment; filename="lower-airway.stl"');
      }
      else {
        $data = json_decode((string) $upstream->getBody(), TRUE, 8, JSON_THROW_ON_ERROR);
        if ($action === 'create') {
          $id = $data['sessionID'] ?? '';
          if (!is_string($id) || !preg_match('/^[a-f0-9]{64}$/D', $id)) {
            throw new \UnexpectedValueException();
          }
          $jobs[$id] = time();
          $session->set($jobKey, array_slice($jobs, -4, NULL, TRUE));
          $data = ['sessionID' => $id];
        }
        else {
          if (!is_string($data['status'] ?? NULL)) {
            throw new \UnexpectedValueException();
          }
          $data = ['status' => mb_substr($data['status'], 0, 240)];
        }
        $response = new JsonResponse($data);
      }
    }
    catch (\Exception $error) {
      $this->logger->warning('EPA generation @action failed (@type).', [
        '@action' => $action,
        '@type' => get_class($error),
      ]);
      $response = new JsonResponse(['error' => 'The EPA generation service is unavailable. Please try again later.'], 502);
    }
    $response->headers->set('Cache-Control', 'private, no-store');
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    return $response;
  }

}
