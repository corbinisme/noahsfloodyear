<?php

declare(strict_types=1);

namespace Drupal\contentimport\Controller;

use Drupal\contentimport\ContentImporter;
use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeTypeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves sample CSV files for the content import form.
 */
class ContentImportController extends ControllerBase {

  /**
   * Constructs the controller.
   *
   * @param \Drupal\contentimport\ContentImporter $importer
   *   The content importer.
   */
  public function __construct(protected ContentImporter $importer) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('contentimport.importer'));
  }

  /**
   * Returns a CSV containing only the header row for a content type.
   *
   * The file is generated on the fly, so nothing is written to the public
   * files directory.
   *
   * @param \Drupal\node\NodeTypeInterface $node_type
   *   The content type.
   * @param string $mode
   *   Either "create" or "update" (restricted by the route).
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The CSV download.
   */
  public function sample(NodeTypeInterface $node_type, string $mode): Response {
    $stream = fopen('php://temp', 'r+');
    fputcsv($stream, $this->importer->getSampleHeader($node_type->id(), $mode), ',', '"', '\\');
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);

    $response = new Response($csv);
    $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
    $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
      HeaderUtils::DISPOSITION_ATTACHMENT,
      $node_type->id() . '-' . $mode . '.csv',
    ));
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');
    return $response;
  }

}
