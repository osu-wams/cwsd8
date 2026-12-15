<?php

declare(strict_types=1);

namespace Drush\Commands;

use Consolidation\OutputFormatters\FormatterManager;
use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\layout_builder\Plugin\SectionStorage\OverridesSectionStorage;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\user\Entity\User;
use Drush\Attributes as CLI;
use Drush\Formatters\FormatterTrait;
use Drush\Utils\StringUtils;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: self::NAME,
    description: 'Audits Layout Builder inline-block Paragraph access'
)]
#[CLI\FieldLabels(
    labels: [
    'nid' => 'NID',
    'node_revision' => 'Revision ID',
    'bundle' => 'Bundle',
    'title' => 'Title',
    'section' => 'Section',
    'block_id' => 'Block ID',
    'block_bundle' => 'Block Bundle',
    'layout_revision' => 'Layout Revision',
    'default_revision' => 'Default Revision',
    'layout_view' => 'Layout view',
    'layout_view_revision' => 'View Revision',
    'default_view' => 'Default View',
    'paragraph_count' => 'Paragraphs',
    'failed_count' => 'Failed',
    'status' => 'Status',
    'reason' => 'Reason',
    ]
)]
#[CLI\Formatter(returnType: RowsOfFields::class, defaultFormatter: 'table')]
class InlineBlockParagraphsRevisionCommand extends Command
{

    use AutowireTrait;
    use FormatterTrait;

    public const int BATCH_SIZE = 50;

    public const string NAME = 'osu:layout-paragraph-audit';

    public function __construct(
        private readonly FormatterManager $formatterManager,
        private readonly EntityTypeManagerInterface $entityTypeManager,
    ) {
        parent::__construct();
    }

    public function doExecute(InputInterface $input, OutputInterface $output)
    {
        /**
         * @var \Drupal\Core\Entity\RevisionableStorageInterface $nodeStorage
         */
        $nodeStorage = $this->entityTypeManager->getStorage('node');
        /**
         * @var \Drupal\Core\Entity\RevisionableStorageInterface $blockStorage
         */
        $blockStorage = $this->entityTypeManager->getStorage('block_content');
        /**
         * @var \Drupal\Core\Entity\RevisionableStorageInterface $paragraphStorage
         */
        $paragraphStorage = $this->entityTypeManager->getStorage('paragraph');

        $query = $nodeStorage->getQuery()
            ->accessCheck(false)
            ->exists(OverridesSectionStorage::FIELD_NAME);

        $inputNids = StringUtils::csvToArray((string) $input->getArgument('nids'));

        if ($inputNids) {
            $query->condition('nid', $inputNids, 'IN');
        }

        if ($input->getOption('bundle')) {
            $query->condition('type', $input->getOption('bundle'), '=');
        }

        if ($input->getOption('limit')) {
            $query->pager($input->getOption('limit'));
        }

        $showAll = (bool) $input->getOption('all');

        $nids = $query->execute();
        $anonymous = User::getAnonymousUser();
        $rows = [];
        $candidateBlocks = 0;
        $failedParagraphs = 0;

        foreach (array_chunk($nids, self::BATCH_SIZE) as $batch) {
            /**
             * @var \Drupal\node\Entity\Node[] $nodes
             */
            $nodes = $nodeStorage->loadMultiple($batch);

            foreach ($nodes as $defaultNode) {
                if (!$defaultNode->hasField(OverridesSectionStorage::FIELD_NAME)) {
                    continue;
                }

                /**
                 * @var \Drupal\layout_builder\Field\LayoutSectionItemList $layoutField
                 */
                $layoutField = $defaultNode->get(OverridesSectionStorage::FIELD_NAME);

                foreach ($layoutField->getSections() as $sectionDelta => $section) {
                    foreach ($section->getComponents() as $component) {
                        $configuration = $component->get('configuration');

                        if (!str_starts_with($configuration['id'] ?? '', 'inline_block:')) {
                            continue;
                        }
                        $blockId = (int) ($configuration['block_id'] ?? 0);
                        $blockRevisionId = (int) ($configuration['block_revision_id'] ?? 0);

                        if ($blockId === 0 || $blockRevisionId === 0) {
                            continue;
                        }

                        $layoutBlock = $blockStorage->loadRevision($blockRevisionId);
                        $defaultBlock = $blockStorage->load($blockId);

                        if (!$layoutBlock instanceof ContentEntityInterface || !$defaultBlock instanceof ContentEntityInterface) {
                              $rows[] = [
                              'nid' => (int) $defaultNode->id(),
                              'node_revision' => (int) $defaultNode
                                ->getRevisionId(),
                              'bundle' => $defaultNode->bundle(),
                              'title' => $defaultNode->getTitle(),
                              'section' => (string) $sectionDelta,
                              'block_id' => $blockId,
                              'block_bundle' => '',
                              'layout_revision' => $blockRevisionId,
                              'default_revision' => $defaultBlock
                              instanceof ContentEntityInterface
                              ? (int) $defaultBlock->getRevisionId()
                              : '',
                              'layout_view' => 'Missing',
                              'layout_view_revision' => 'Missing',
                              'default_view' => 'Missing',
                              'paragraph_count' => 0,
                              'failed_count' => 0,
                              'status' => 'BROKEN',
                              'reason' => 'Block or block revision missing',
                              ];

                              ++$candidateBlocks;

                              continue;
                        }
                        $defaultRevisionId = (int) $defaultBlock->getRevisionId();
                        $revisionMismatch = (
                        $blockRevisionId !== $defaultRevisionId
                          );
                        $layoutView = $layoutBlock->access(
                            'view',
                            $anonymous,
                            true,
                        );
                        $layoutViewRevision = $layoutBlock->access(
                            'view revision',
                            $anonymous,
                            true,
                        );
                        $defaultView = $defaultBlock->access(
                            'view',
                            $anonymous,
                            true,
                        );

                        $paragraphResults = $this->inspectParagraphs(
                            $layoutBlock,
                            $paragraphStorage,
                        );

                        $failedResults = array_filter(
                            $paragraphResults,
                            static fn (array $result): bool => $result['view'] !== 'Allowed',
                        );
                          $failedCount = \count($failedResults);
                          $failedParagraphs += $failedCount;

                          $isCandidate = (
                          $revisionMismatch
                          && $layoutView->isAllowed()
                          && $failedCount > 0
                          );

                        if (!$showAll && !$isCandidate) {
                            continue;
                        }

                        if ($isCandidate) {
                            ++$candidateBlocks;
                        }

                          $reasons = [];

                        if ($revisionMismatch) {
                            $reasons[]
                            = 'layout/default revision mismatch';
                        }

                        if ($layoutView->isAllowed()
                            && !$layoutViewRevision->isAllowed()
                        ) {
                              $reasons[]
                              = 'view allowed but view revision denied';
                        }

                        if (!$defaultView->isAllowed()) {
                              $reasons[]
                              = 'default block revision not viewable';
                        }

                        if ($failedCount > 0) {
                            $reasons[] = \sprintf(
                                '%d Paragraph revision(s) not viewable',
                                $failedCount,
                            );
                        }
                        $rows[] = [
                        'nid' => (int) $defaultNode->id(),
                        'node_revision' => (int) $defaultNode
                        ->getRevisionId(),
                        'bundle' => $defaultNode->bundle(),
                        'title' => $defaultNode->getTitle(),
                        'section' => (string) $sectionDelta,
                        'block_id' => $blockId,
                        'block_bundle' => $layoutBlock->bundle(),
                        'layout_revision' => $blockRevisionId,
                        'default_revision' => $defaultRevisionId,
                        'layout_view' => $this->accessStatus(
                            $layoutView,
                        ),
                        'layout_view_revision' => $this->accessStatus(
                            $layoutViewRevision,
                        ),
                        'default_view' => $this->accessStatus(
                            $defaultView,
                        ),
                          'paragraph_count' => \count($paragraphResults),
                          'failed_count' => $failedCount,
                          'status' => $isCandidate ? 'BROKEN' : 'OK',
                          'reason' => implode('; ', $reasons),
                        ];
                    }
                }
            }
            $nodeStorage->resetCache($batch);
            $blockStorage->resetCache();
            $paragraphStorage->resetCache();
        }

        return new RowsOfFields($rows);
    }

    #[\Override]
    protected function configure()
    {
        $this->addArgument(
            'nids',
            InputArgument::OPTIONAL,
            'Comma-seperated list of Node Ids to audit.'
        );
        $this->addOption(
            'bundle',
            null,
            InputOption::VALUE_REQUIRED,
            'Node bundle to audit',
        );
        $this->addOption(
            'limit',
            null,
            InputOption::VALUE_REQUIRED,
            'Maximum number of published nodes to examine.'
        );
        $this->addOption(
            'all',
            null,
            InputOption::VALUE_NONE,
            'Show every inline block, including blocks that appear healthy.'
        );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $data = $this->doExecute($input, $output);
        $this->writeFormattedOutput($input, $output, $data);

        return Command::SUCCESS;
    }

    private function accessStatus(AccessResultInterface $result): string
    {
        if ($result->isAllowed()) {
            return 'Allowed';
        }

        if ($result->isForbidden()) {
            return 'Forbidden';
        }

        return 'Neutral';
    }

    private function inspectParagraphs(
        ContentEntityInterface $block,
        RevisionableStorageInterface $paragraphStorage,
    ): array {
        $results = [];
        $visited = [];

        foreach ($block->getFields() as $field) {
            if (!$this->isParagraphReferenceField($field)) {
                continue;
            }

            foreach ($field as $item) {
                $paragraphId = (int) ($item->target_id ?? 0);
                $paragraphRevisionId = (int) (
                $item->target_revision_id ?? 0
                );

                if ($paragraphRevisionId === 0) {
                        continue;
                }

                $paragraph = $paragraphStorage->loadRevision(
                    $paragraphRevisionId,
                );

                if (!$paragraph instanceof ParagraphInterface) {
                        $results[] = [
                      'id' => $paragraphId,
                      'revision_id' => $paragraphRevisionId,
                      'depth' => 0,
                      'view' => 'Missing',
                        ];

                        continue;
                }

                $this->inspectParagraphTree(
                    $paragraph,
                    $paragraphStorage,
                    0,
                    $visited,
                    $results,
                );
            }
        }

        return $results;
    }

    private function inspectParagraphTree(
        ParagraphInterface $paragraph,
        RevisionableStorageInterface $paragraphStorage,
        int $depth,
        array &$visited,
        array &$results,
    ): void {
        $paragraphRevisionId = (int) $paragraph->getRevisionId();
        $visitKey = \sprintf(
            '%s:%d',
            $paragraph->id(),
            $paragraphRevisionId,
        );

        if (isset($visited[$visitKey])) {
            return;
        }

        $visited[$visitKey] = true;
        $anonymous = User::getAnonymousUser();

        $results[] = [
        'id' => (int) $paragraph->id(),
        'revision_id' => $paragraphRevisionId,
        'depth' => $depth,
        'view' => $this->accessStatus(
            $paragraph->access('view', $anonymous, true),
        ),
        ];

        foreach ($paragraph->getFields() as $field) {
            if (!$this->isParagraphReferenceField($field)) {
                continue;
            }

            foreach ($field as $item) {
                $childId = (int) ($item->target_id ?? 0);
                $childRevisionId = (int) (
                $item->target_revision_id ?? 0
                );

                if ($childRevisionId === 0) {
                      continue;
                }

                $child = $paragraphStorage->loadRevision(
                    $childRevisionId,
                );

                if (!$child instanceof ParagraphInterface) {
                      $results[] = [
                        'id' => $childId,
                        'revision_id' => $childRevisionId,
                        'depth' => $depth + 1,
                        'view' => 'Missing',
                      ];

                      continue;
                }

                $this->inspectParagraphTree(
                    $child,
                    $paragraphStorage,
                    $depth + 1,
                    $visited,
                    $results,
                );
            }
        }
    }

    private function isParagraphReferenceField(mixed $field): bool
    {
        if (!$field instanceof EntityReferenceFieldItemListInterface) {
            return false;
        }

        $definition = $field->getFieldDefinition();

        return
        $definition->getType() === 'entity_reference_revisions'
        && $definition->getSetting('target_type') === 'paragraph';
    }

}
