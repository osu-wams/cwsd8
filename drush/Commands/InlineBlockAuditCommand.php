<?php

declare(strict_types=1);

namespace Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\layout_builder\Plugin\SectionStorage\OverridesSectionStorage;
use Drupal\layout_builder\SectionStorage\SectionStorageManager;
use Drush\Style\DrushStyle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: self::NAME,
    description: 'Audit Inline blocks for correct usage records.'
)]
final class InlineBlockAuditCommand extends Command
{

    use AutowireTrait;

    public const string NAME = 'osu:layout-audit';

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly SectionStorageManager $sectionStorageManager,
    ) {
        parent::__construct();
    }

    public function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $nodeStorage = $this->entityTypeManager->getStorage('node');
        $blockStorage = $this->entityTypeManager->getStorage('block_content');
        $usage = \Drupal::service('inline_block.usage');

        $nids = $nodeStorage->getQuery()
            ->accessCheck(false)
            ->exists(OverridesSectionStorage::FIELD_NAME)
            ->execute();
        /**
         * @var \Drupal\node\Entity\Node[] $nodes
         */
        $nodes = $nodeStorage->loadMultiple($nids);

        foreach ($nodes as $node) {
            $nid = $node->id;

            if (!$node || !$node->hasField('layout_builder__layout')) {
                continue;
            }
            // $sectionStorage = $this->sectionStorageManager->load('overrides', ['entity' => $node]);
            // $sections = $sectionStorage->getSections();

            foreach ($node->get('layout_builder__layout')->getValue() as $item) {
                $section = $item['section'];

                foreach ($section->getComponents() as $component) {
                    $configuration = $component->get('configuration');

                    if (!str_starts_with($configuration['id'] ?? '', 'inline_block:')) {
                        continue;
                    }

                    $revision_id = $configuration['block_revision_id'] ?? null;

                    if (!$revision_id) {
                        continue;
                    }

                    $block = $blockStorage->loadRevision($revision_id);

                    if (!$block) {
                        $output->writeln(
                            "MISSING_BLOCK: Node {$nid}, revision {$revision_id}"
                        );

                        continue;
                    }

                    $info = $usage->getUsage($block->id());

                    if (!$info) {
                        $output->writeln(
                            "MISSING: Node {$nid}, block {$block->id()}, revision {$revision_id}"
                        );
                    }
                    elseif ($info->layout_entity_type !== 'node'
                        || (string) $info->layout_entity_id !== (string) $nid
                    ) {
                        $output->writeln(
                            "MISMATCH: Node {$nid}, block {$block->id()}, "
                            . "recorded owner {$info->layout_entity_type}:{$info->layout_entity_id}"
                        );
                    }
                }
            }
        }

        return Command::SUCCESS;
    }

    #[\Override]
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->doExecute($input, $output);
        $io = new DrushStyle($input, $output);
        $io->success('Done');

        return Command::SUCCESS;
    }

}
