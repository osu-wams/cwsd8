<?php

declare(strict_types=1);

namespace Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\layout_builder\InlineBlockUsageInterface;
use Drupal\layout_builder\Plugin\SectionStorage\OverridesSectionStorage;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\NodeInterface;
use Drush\Style\DrushStyle;
use Drush\Utils\StringUtils;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: self::NAME,
    description: 'Audit Inline blocks for correct usage records.'
)]
final class InlineBlockAuditCommand extends Command
{

    use AutowireTrait;

    public const string NAME = 'osu:layout-audit';

    private const int BATCH_SIZE = 50;

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly InlineBlockUsageInterface $inlineBlockUsage,
    ) {
        parent::__construct();
    }

    public function doExecute(InputInterface $input, OutputInterface $output): int
    {
        /**
         * @var \Drupal\Core\Entity\RevisionableStorageInterface $nodeStorage
         */
        $nodeStorage = $this->entityTypeManager->getStorage('node');
        /**
         * @var \Drupal\Core\Entity\RevisionableStorageInterface $blockStorage
         */
        $blockStorage = $this->entityTypeManager->getStorage('block_content');

        $query = $nodeStorage->getQuery()
            ->accessCheck(false)
            ->exists(OverridesSectionStorage::FIELD_NAME);

        $inputNids = StringUtils::csvToArray((string) $input->getArgument('nids'));

        if ($inputNids) {
            $query->condition('nid', $inputNids, 'IN');
        }

        $nids = $query->execute();

        foreach (array_chunk($nids, self::BATCH_SIZE) as $batch) {
            /**
             * @var \Drupal\node\Entity\Node[] $nodes
             */
            $nodes = $nodeStorage->loadMultiple($batch);

            foreach ($nodes as $defaultNode) {
                $nid = $defaultNode->id();
                // Create an array of our Default Revision.
                $revisions = [$defaultNode->getRevisionId() => $defaultNode];
                // Get the latest revsion ID of a node to check if we have drafts.
                $latestRevisionId = $nodeStorage->getLatestRevisionId($nid);

                // This adds the possible draft revisions to the array for checking.
                if ($latestRevisionId && $latestRevisionId !== $defaultNode->getRevisionId()) {
                    $latestNode = $nodeStorage->loadRevision($latestRevisionId);

                    if ($latestNode) {
                        $revisions[$latestRevisionId] = $latestNode;
                    }
                }

                foreach ($revisions as $node) {
                    $this->auditNode($node, $blockStorage, $input, $output);
                }
            }
            // Clear caches of all the nodes we touched.
            $nodeStorage->resetCache(array_keys($nodes));
            $blockStorage->resetCache();
        }

        return Command::SUCCESS;
    }

    #[\Override]
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->doExecute($input, $output);
        $io = new DrushStyle($input, $output);

        if ($result === Command::SUCCESS) {
            $io->success('Done');
        }

        return $result;
    }

    #[\Override]
    protected function configure()
    {
        $this->addArgument(
            'nids',
            InputArgument::OPTIONAL,
            'Comma-seperated list of Node Ids to audit.'
        )
            ->addOption(
                'fix',
                null,
                InputOption::VALUE_NONE,
                'Restore missing inline block usage records.'
            );
    }

    /**
     * Perform an Audit of the Layout builder component.
     */
    private function auditComponent(SectionComponent $component, NodeInterface $node, RevisionableStorageInterface $blockStorage, InputInterface $input, OutputInterface $output): void
    {
        $configuration = $component->get('configuration');

        if (!str_starts_with($configuration['id'] ?? '', 'inline_block:')) {
            return;
        }

        $nid = $node->id();
        $nodeRevisionId = $node->getRevisionId();
        $blockRevisionId = $configuration['block_revision_id'] ?? null;

        if (!$blockRevisionId) {
            return;
        }
        $block = $blockStorage->loadRevision($blockRevisionId);

        if (!$block) {
            $output->writeln(
                "MISSING_BLOCK: Node {$nid} (revision {$nodeRevisionId}), revision {$blockRevisionId}"
            );

            return;
        }

        $info = $this->inlineBlockUsage->getUsage($block->id());

        if (!$info) {
            if ($input->getOption('fix')) {
                $this->inlineBlockUsage->addUsage($block->id(), $node);

                $output->writeln("FIXED: Node {$nid}, block {$block->id()}");
            }
            else {
                $output->writeln(
                    "MISSING: Node {$nid} (revision {$nodeRevisionId}), block {$block->id()}, revision {$blockRevisionId}"
                );
            }
        }
        elseif ($info->layout_entity_type !== 'node'
            || (string) $info->layout_entity_id !== (string) $nid
        ) {
            $output->writeln(
                "MISMATCH: Node {$nid}, block {$block->id()}, recorded owner {$info->layout_entity_type}:{$info->layout_entity_id}"
            );
        }
    }

    /**
     * Perform an audio of the node for block ownership issues.
     */
    private function auditNode(NodeInterface $node, RevisionableStorageInterface $blockStorage, InputInterface $input, OutputInterface $output): void
    {
        if (!$node->hasField(OverridesSectionStorage::FIELD_NAME)) {
            return;
        }
        /**
         * @var \Drupal\layout_builder\Field\LayoutSectionItemList $layoutField
         */
        $layoutField = $node->get(OverridesSectionStorage::FIELD_NAME);

        foreach ($layoutField->getSections() as $section) {
            foreach ($section->getComponents() as $component) {
                $this->auditComponent($component, $node, $blockStorage, $input, $output);
            }
        }
    }

}
