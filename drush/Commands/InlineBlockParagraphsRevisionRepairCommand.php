<?php

declare(strict_types=1);

namespace Drush\Commands;

use Drupal\block_content\BlockContentInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\layout_builder\Field\LayoutSectionItemList;
use Drupal\layout_builder\InlineBlockUsageInterface;
use Drupal\layout_builder\Plugin\SectionStorage\OverridesSectionStorage;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\user\Entity\User;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: self::NAME,
    description: 'Repairs non-default inline-block revisions used by a published Layout Builder override',
)]
final class InlineBlockParagraphsRevisionRepairCommand extends Command
{

    use AutowireTrait;

    public const string NAME = 'osu:layout-paragraph-repair';

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        #[Autowire(service: 'inline_block.usage')]
        private readonly InlineBlockUsageInterface $inlineBlockUsage,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addArgument(
            'nid',
            InputArgument::REQUIRED,
            'Node ID to inspect and repair.',
        );

        $this->addOption(
            'block-id',
            null,
            InputOption::VALUE_REQUIRED,
            'Repair only this inline block ID.',
        );

        $this->addOption(
            'apply',
            null,
            InputOption::VALUE_NONE,
            'Apply the repair. Without this option, the command is read-only.',
        );

        $this->addOption(
            'yes',
            'y',
            InputOption::VALUE_NONE,
            'Skip the confirmation prompt when used with --apply.',
        );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $nid = filter_var(
            $input->getArgument('nid'),
            \FILTER_VALIDATE_INT,
            [
            'options' => [
            'min_range' => 1,
            ],
            ],
        );

        if ($nid === false) {
            $output->writeln(
                '<error>The NID must be a positive integer.</error>',
            );

            return Command::INVALID;
        }

        $blockIdOption = $input->getOption('block-id');
        $requestedBlockId = null;

        if ($blockIdOption !== null && $blockIdOption !== '') {
            $requestedBlockId = filter_var(
                $blockIdOption,
                \FILTER_VALIDATE_INT,
                [
                'options' => [
                'min_range' => 1,
                ],
                ],
            );

            if ($requestedBlockId === false) {
                $output->writeln(
                    '<error>The block ID must be a positive integer.</error>',
                );

                  return Command::INVALID;
            }
        }

        $apply = (bool) $input->getOption('apply');
        $nodeStorage = $this->entityTypeManager->getStorage('node');
        $blockStorage = $this->entityTypeManager->getStorage('block_content');
        $paragraphStorage = $this->entityTypeManager->getStorage('paragraph');

        \assert($nodeStorage instanceof RevisionableStorageInterface);
        \assert($blockStorage instanceof RevisionableStorageInterface);
        \assert($paragraphStorage instanceof RevisionableStorageInterface);

        $node = $nodeStorage->load($nid);

        if (!$node instanceof NodeInterface) {
            $output->writeln(
                \sprintf('<error>Node %d was not found.</error>', $nid),
            );

            return Command::FAILURE;
        }

        if (!$node->isPublished()) {
            $output->writeln(
                \sprintf(
                    '<error>Node %d is not published. No changes made.</error>',
                    $nid,
                ),
            );

            return Command::FAILURE;
        }

        if (!$node->isDefaultRevision()) {
            $output->writeln(
                \sprintf(
                    '<error>Node %d did not load as its default revision.</error>',
                    $nid,
                ),
            );

            return Command::FAILURE;
        }

        $defaultNodeRevisionId = (int) $node->getRevisionId();
        $latestNodeRevisionId = (int) $nodeStorage->getLatestRevisionId($nid);

        if ($defaultNodeRevisionId !== $latestNodeRevisionId) {
            $output->writeln(
                \sprintf(
                    '<error>Node %d has a pending revision: default %d, latest %d. Publish or discard the draft before repairing blocks.</error>',
                    $nid,
                    $defaultNodeRevisionId,
                    $latestNodeRevisionId,
                ),
            );

            return Command::FAILURE;
        }

        if (!$node->hasField(OverridesSectionStorage::FIELD_NAME) || $node->get(OverridesSectionStorage::FIELD_NAME)->isEmpty()
        ) {
            $output->writeln(
                \sprintf(
                    '<info>Node %d has no Layout Builder override.</info>',
                    $nid,
                ),
            );

            return Command::SUCCESS;
        }

        $anonymous = User::getAnonymousUser();
        $candidates = [];

        $layoutField = $node->get(OverridesSectionStorage::FIELD_NAME);

        \assert($layoutField instanceof LayoutSectionItemList);

        $sections = $layoutField->getSections();

        foreach ($sections as $sectionDelta => $section) {
            foreach ($section->getComponents() as $component) {
                $configuration = $component->get('configuration');
                $pluginId = (string) ($configuration['id'] ?? '');

                if (!str_starts_with($pluginId, 'inline_block:')) {
                    continue;
                }

                $blockId = (int) ($configuration['block_id'] ?? 0);
                $layoutRevisionId = (int) (
                $configuration['block_revision_id'] ?? 0
                );

                if ($blockId === 0 || $layoutRevisionId === 0) {
                      continue;
                }

                if ($requestedBlockId !== null
                    && $requestedBlockId !== $blockId
                ) {
                    continue;
                }

                $layoutBlock = $blockStorage->loadRevision(
                    $layoutRevisionId,
                );
                $defaultBlock = $blockStorage->load($blockId);

                \assert($layoutBlock instanceof BlockContentInterface);

                if (!$layoutBlock instanceof ContentEntityInterface
                    || !$defaultBlock instanceof ContentEntityInterface
                ) {
                    $output->writeln(
                        \sprintf(
                            '<comment>Skipping block %d: block or revision %d is missing.</comment>',
                            $blockId,
                            $layoutRevisionId,
                        ),
                    );

                          continue;
                }

                if (method_exists($layoutBlock, 'isReusable')
                    && $layoutBlock->isReusable()
                ) {
                    $output->writeln(
                        \sprintf(
                            '<comment>Skipping block %d: the block is reusable.</comment>',
                            $blockId,
                        ),
                    );

                    continue;
                }

                if (!$layoutBlock->isPublished()) {
                    $output->writeln(
                        \sprintf(
                            '<comment>Skipping block %d revision %d: the block revision is unpublished.</comment>',
                            $blockId,
                            $layoutRevisionId,
                        ),
                    );

                    continue;
                }

                $defaultRevisionId = (int) $defaultBlock
                ->getRevisionId();

                if ($layoutRevisionId === $defaultRevisionId) {
                    continue;
                }

                $usage = $this->inlineBlockUsage->getUsage($blockId);

                if ($usage === false
                    || $usage->layout_entity_type !== 'node'
                    || (int) $usage->layout_entity_id !== $nid
                ) {
                    $output->writeln(
                        \sprintf(
                            '<comment>Skipping block %d: inline_block_usage does not identify node %d as its owner.</comment>',
                            $blockId,
                            $nid,
                        ),
                    );

                    continue;
                }

                $layoutView = $layoutBlock->access(
                    'view',
                    $anonymous,
                    true,
                );

                if (!$layoutView->isAllowed()) {
                    $output->writeln(
                        \sprintf(
                            '<comment>Skipping block %d revision %d: normal anonymous view access is not allowed.</comment>',
                            $blockId,
                            $layoutRevisionId,
                        ),
                    );

                          continue;
                }

                $paragraphResults = $this->inspectParagraphs(
                    $layoutBlock,
                    $paragraphStorage,
                    $anonymous,
                );

                $failedParagraphs = array_filter(
                    $paragraphResults,
                    static fn (array $result): bool => $result['view'] !== 'Allowed',
                );

                if (!$failedParagraphs) {
                      continue;
                }

                $candidates[] = [
                'section' => (string) $sectionDelta,
                'component_uuid' => $component->getUuid(),
                'block_id' => $blockId,
                'block_bundle' => $layoutBlock->bundle(),
                'layout_revision' => $layoutRevisionId,
                'default_revision' => $defaultRevisionId,
                'paragraph_count' => \count($paragraphResults),
                'failed_count' => \count($failedParagraphs),
                ];
            }
        }

        if (!$candidates) {
            $output->writeln(
                \sprintf(
                    '<info>No repair candidates found on node %d.</info>',
                    $nid,
                ),
            );

            return Command::SUCCESS;
        }

        $output->writeln(
            \sprintf(
                'Node %d, revision %d:',
                $nid,
                $defaultNodeRevisionId,
            ),
        );

        foreach ($candidates as $candidate) {
            $output->writeln(
                \sprintf(
                    '  Block %d (%s): promote revision %d over current default %d; %d of %d Paragraph revisions are inaccessible.',
                    $candidate['block_id'],
                    $candidate['block_bundle'],
                    $candidate['layout_revision'],
                    $candidate['default_revision'],
                    $candidate['failed_count'],
                    $candidate['paragraph_count'],
                ),
            );
        }

        if (!$apply) {
            $output->writeln('');
            $output->writeln(
                '<comment>Dry run only. Rerun with --apply to perform the repair.</comment>',
            );

            return Command::SUCCESS;
        }

        if (!(bool) $input->getOption('yes')) {
            $helper = $this->getHelper('question');
            $question = new ConfirmationQuestion(
                \sprintf(
                    'Promote %d block revision(s) to default? [y/N] ',
                    \count($candidates),
                ),
                false,
            );

            if (!$helper->ask($input, $output, $question)) {
                $output->writeln('<comment>No changes made.</comment>');

                return Command::SUCCESS;
            }
        }

        $failureCount = 0;

        foreach ($candidates as $candidate) {
            $blockId = $candidate['block_id'];
            $layoutRevisionId = $candidate['layout_revision'];

            try {
                $blockStorage->resetCache([$blockId]);
                $nodeStorage->resetCache([$nid]);

                $currentNode = $nodeStorage->load($nid);
                $currentDefaultBlock = $blockStorage->load($blockId);
                $layoutBlock = $blockStorage->loadRevision(
                    $layoutRevisionId,
                );

                if (!$currentNode instanceof NodeInterface
                    || !$currentDefaultBlock instanceof ContentEntityInterface
                    || !$layoutBlock instanceof ContentEntityInterface
                ) {
                    throw new \RuntimeException(
                        'The node or block could not be reloaded.',
                    );
                }

                $currentNodeRevisionId = (int) $currentNode->getRevisionId();
                $latestNodeRevisionId = (int) $nodeStorage
                ->getLatestRevisionId($nid);

                if ($currentNodeRevisionId !== $latestNodeRevisionId) {
                    throw new \RuntimeException(
                        \sprintf(
                            'Node %d has a pending revision. No repair was applied.',
                            $nid,
                        ),
                    );
                }

                if (!$this->nodeUsesBlockRevision(
                    $currentNode,
                    $blockId,
                    $layoutRevisionId,
                )
                ) {
                    throw new \RuntimeException(
                        \sprintf(
                            'Node %d no longer references block %d revision %d.',
                            $nid,
                            $blockId,
                            $layoutRevisionId,
                        ),
                    );
                }

                if ((int) $layoutBlock->id() !== $blockId) {
                    throw new \RuntimeException(
                        \sprintf(
                            'Revision %d belongs to block %s, not block %d.',
                            $layoutRevisionId,
                            $layoutBlock->id(),
                            $blockId,
                        ),
                    );
                }

                if ($layoutBlock->isNewRevision()) {
                    throw new \RuntimeException(
                        \sprintf(
                            'Block %d revision %d was loaded as a new revision.',
                            $blockId,
                            $layoutRevisionId,
                        ),
                    );
                }

                if ($layoutBlock->isDefaultRevision()) {
                    $output->writeln(
                        \sprintf(
                            '<info>Block %d revision %d is already default.</info>',
                            $blockId,
                            $layoutRevisionId,
                        ),
                    );

                    continue;
                }

                $layoutBlock->isDefaultRevision(true);
                $layoutBlock->save();

                $blockStorage->resetCache([$blockId]);

                $reloadedDefault = $blockStorage->load($blockId);

                if (!$reloadedDefault instanceof ContentEntityInterface
                    || (int) $reloadedDefault->getRevisionId() !== $layoutRevisionId
                ) {
                    throw new \RuntimeException(
                        \sprintf(
                            'Expected default revision %d, but block %d loaded revision %s.',
                            $layoutRevisionId,
                            $blockId,
                            $reloadedDefault?->getRevisionId() ?? 'none',
                        ),
                    );
                }

                $output->writeln(
                    \sprintf(
                        '<info>Repaired block %d: revision %d is now default.</info>',
                        $blockId,
                        $layoutRevisionId,
                    ),
                );
            }
            catch (\Throwable $exception) {
                ++$failureCount;

                $output->writeln(
                    \sprintf(
                        '<error>Unable to repair block %d revision %d: %s</error>',
                        $blockId,
                        $layoutRevisionId,
                        $exception->getMessage(),
                    ),
                );
            }
        }

        if ($failureCount > 0) {
            return Command::FAILURE;
        }

        $this->entityTypeManager
            ->getViewBuilder('node')
            ->resetCache([$node]);

        $output->writeln('');
        $output->writeln(
            \sprintf(
                '<info>Repair complete. Re-run the audit for node %d.</info>',
                $nid,
            ),
        );

        return Command::SUCCESS;
    }

    /**
     * Finds Paragraph revisions referenced by a block revision.
     */
    private function inspectParagraphs(ContentEntityInterface $block, RevisionableStorageInterface $paragraphStorage, AccountInterface $anonymous): array
    {
        $results = [];
        $visited = [];

        foreach ($block->getFields() as $field) {
            if (!$this->isParagraphReferenceField($field)) {
                continue;
            }

            foreach ($field as $item) {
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
                      'id' => (int) ($item->target_id ?? 0),
                      'revision_id' => $paragraphRevisionId,
                      'view' => 'Missing',
                        ];

                        continue;
                }

                $this->inspectParagraphTree(
                    $paragraph,
                    $paragraphStorage,
                    $anonymous,
                    $visited,
                    $results,
                );
            }
        }

        return $results;
    }

    /**
     * Recursively examines Paragraph access.
     */
    private function inspectParagraphTree(ParagraphInterface $paragraph, RevisionableStorageInterface $paragraphStorage, AccountInterface $anonymous, array &$visited, array &$results): void
    {
        $revisionId = (int) $paragraph->getRevisionId();
        $key = $paragraph->id() . ':' . $revisionId;

        if (isset($visited[$key])) {
            return;
        }

        $visited[$key] = true;

        $access = $paragraph->access(
            'view',
            $anonymous,
            true,
        );

        $results[] = [
        'id' => (int) $paragraph->id(),
        'revision_id' => $revisionId,
        'view' => $access->isAllowed()
        ? 'Allowed'
        : ($access->isForbidden() ? 'Forbidden' : 'Neutral'),
        ];

        foreach ($paragraph->getFields() as $field) {
            if (!$this->isParagraphReferenceField($field)) {
                continue;
            }

            foreach ($field as $item) {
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
                        'id' => (int) ($item->target_id ?? 0),
                        'revision_id' => $childRevisionId,
                        'view' => 'Missing',
                      ];

                      continue;
                }

                $this->inspectParagraphTree(
                    $child,
                    $paragraphStorage,
                    $anonymous,
                    $visited,
                    $results,
                );
            }
        }
    }

    /**
     * Determines whether a field references Paragraph revisions.
     */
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

    private function nodeUsesBlockRevision(NodeInterface $node, int $blockId, int $blockRevisionId): bool
    {
        if (!$node->hasField(OverridesSectionStorage::FIELD_NAME)
            || $node->get(OverridesSectionStorage::FIELD_NAME)->isEmpty()
        ) {
            return false;
        }

        $layoutField = $node->get(OverridesSectionStorage::FIELD_NAME);

        \assert($layoutField instanceof LayoutSectionItemList);

        $sections = $layoutField->getSections();

        foreach ($sections as $section) {
            foreach ($section->getComponents() as $component) {
                $configuration = $component->get('configuration');

                if ((int) ($configuration['block_id'] ?? 0) === $blockId
                    && (int) ($configuration['block_revision_id'] ?? 0) === $blockRevisionId
                ) {
                    return true;
                }
            }
        }

        return false;
    }

}
