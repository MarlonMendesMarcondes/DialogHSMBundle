<?php

declare(strict_types=1);

namespace MauticPlugin\DialogHSMBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\DialogHSMBundle\Entity\WhatsAppNumber;
use MauticPlugin\DialogHSMBundle\Service\WebhookRegistrar;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Registra (ou atualiza) na 360dialog a URL do webhook com o token secreto de cada número.
 * Faz o mesmo que o botão "Registrar / Atualizar" do formulário do número, para todos de uma vez.
 *
 * O host da URL é o do site_url quando um POST de teste confirma que ele chega nesta instância (troca de
 * domínio); senão fica o do destino "mautic" que a 360dialog já tem.
 * Rodar primeiro com --dry-run para conferir as URLs e os destinos extras a apagar.
 */
#[AsCommand(
    name: 'dialoghsm:webhook:register',
    description: 'Registra na 360dialog a URL do webhook com o token secreto de cada número'
)]
class RegisterWebhookCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly WebhookRegistrar $registrar,
        private readonly CoreParametersHelper $coreParameters,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('number', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Id do número (pode repetir); sem a opção, todos com chave da API')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra as URLs, sem chamar a 360dialog para registrar nem gravar o token');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $ids    = array_map('intval', (array) $input->getOption('number'));

        $repo    = $this->entityManager->getRepository(WhatsAppNumber::class);
        $numbers = [] === $ids ? $repo->findAll() : $repo->findBy(['id' => $ids]);
        $numbers = array_values(array_filter($numbers, static fn (WhatsAppNumber $n): bool => '' !== (string) $n->getApiKey()));

        if ([] === $numbers) {
            $io->writeln('Nenhum número com chave da API.');

            return Command::SUCCESS;
        }

        $siteUrl = (string) $this->coreParameters->get('site_url');
        $failed  = 0;
        foreach ($numbers as $number) {
            // Sem --number, despublicado é pulado sem contar como falha: o registrador recusaria e a rodada em várias
            // instâncias pararia por um número que ninguém usa. Pedido por --number, a recusa aparece como falha.
            if ([] === $ids && !$number->getIsPublished()) {
                $io->writeln(sprintf('<comment>ignorado</comment> #%d %s (%s) despublicado', (int) $number->getId(), (string) $number->getName(), (string) $number->getPhoneNumber()));
                continue;
            }

            $result = $this->registrar->register($number, '' !== $siteUrl ? $siteUrl : null, $dryRun);
            $label  = sprintf('#%d %s (%s)', (int) $number->getId(), (string) $number->getName(), (string) $number->getPhoneNumber());

            if ($result['success']) {
                $io->writeln(sprintf('<info>OK</info> %s %s %s', $label, $result['action'], $result['url']));
                if ('OK' !== $result['message']) {
                    $io->writeln('  '.$result['message']);
                }
            } else {
                ++$failed;
                $io->writeln(sprintf('<error>FALHA</error> %s [%s] %s', $label, $result['action'], $result['message']));
            }

            foreach ($result['other_destinations'] as $other) {
                $io->writeln(sprintf('  <comment>destino extra a apagar na 360dialog:</comment> %s %s', $other['name'], $other['url']));
            }
        }

        return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
    }
}
