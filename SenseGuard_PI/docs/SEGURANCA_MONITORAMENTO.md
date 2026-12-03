# Configuração e homologação das melhorias

## Banco e execução
Use um banco de teste separado, faça backup, configure `config/config.local.php` seguindo o exemplo e mantenha app.env=development exclusivamente no ambiente local. Banco existente: `php bin/migrate.php --status`, depois `php bin/migrate.php`. Banco novo: utilize as migrações ou schema.sql, observando o nome do banco no SQL. A migração 011 acrescenta campos e tabelas de segurança. Não execute testes em produção. No XAMPP use C:\xampp\php\php.exe se php não estiver no PATH. Abra public/ conforme o README.

## Variáveis de ambiente
Configure no ambiente do processo PHP/Apache, não no JavaScript e não publique segredos. Reinicie o Apache após configurar. A extensão cURL é necessária para envio real; pdo_mysql é necessária para banco.

- SENSEGUARD_SECURITY_KEY: segredo aleatório de pelo menos 32 bytes; gere localmente com `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"` e mantenha estável. Trocar o segredo invalida desafios e códigos de recuperação.
- SENSEGUARD_BREVO_API_KEY e SENSEGUARD_MAIL_FROM (remetente autorizado).
- SENSEGUARD_TWILIO_ACCOUNT_SID, SENSEGUARD_TWILIO_API_KEY, SENSEGUARD_TWILIO_API_SECRET, SENSEGUARD_SMS_FROM (remetente autorizado no destino).
- Para simulação somente em development: SENSEGUARD_SECURITY_TRANSPORT=file; SENSEGUARD_DEV_OUTBOX= caminho absoluto para pasta existente e gravável, fora do projeto e da raiz pública. Restrinja o acesso à pasta ao operador e ao processo PHP; use dados fictícios e limpe os arquivos após o teste. Não configure file em produção.
- O PHP precisa receber as variáveis; em Apache configure a passagem segura no ambiente ou VirtualHost privado. Use HTTPS em produção. Não confunda aceitação de mensagem pelo provedor com entrega efetiva.

## Fluxos
Cadastre uma conta de teste, entre e confirme o e-mail em Configurações. Ative 2FA com senha atual e número com DDI. Confirme o SMS; guarde os dez códigos de recuperação em lugar seguro. Saia e entre novamente. O login requer CSRF obtido da página de login; o segundo fator não pode ser omitido. Recuperação: e-mail verificado e, se ativo, SMS ou backup. Sem e-mail verificado, contate o responsável para estabelecer procedimento seguro de recuperação, sem contornar fatores. Não há cadastro público novo; cadastro segue o modelo administrativo existente.

## Checklist de homologação (pendente até execução)
1. Cadastro válido/inválido/duplicado, conta antiga, confirmação e reenvio; alteração de e-mail deve manter o anterior até confirmar. Teste duas contas tentando utilizar o mesmo endereço.
2. Telefone inválido, ativação, login sem/com 2FA, tentativa de acessar API e dashboard antes do segundo fator, códigos incorretos, vencidos, reutilizados e limite de tentativas. Teste backup após perder acesso ao celular.
3. Desativação e troca de telefone com senha e fator anterior. Teste reset com e sem 2FA, e-mail inexistente, CSRF ausente, chamadas fora de ordem, revogação de outras sessões. Verifique que CRUD administrativo não altera senha/e-mail existentes.
4. Execute o gerador já presente em SenseGuard-Data-Generator conforme README próprio, em banco exclusivamente de teste. Simule dados normais e fora da faixa; mantenha dashboard, máquinas, sensores, histórico e monitor individual abertos. Compare o horário de commit da coleta no banco com o primeiro instante em que aparece na interface. Registre 20 medições (mínimo, mediana e máximo); alvo nominal é 10 s no painel / 15 s no histórico, acrescidos da duração da consulta. Não trate o alvo como medição real.
5. Confira filtros, página inicial e páginas posteriores do histórico, rolagem, modais, busca, falhas de rede e retomada, duplicações, limites mínimo/máximo, séries vazias e seleção de períodos. Revise consultas com EXPLAIN e volume representativo.
6. Teste teclado, leitor de tela, mobile/desktop, temas claro/escuro, contraste, foco e regressão de CRUD, ordens e integrações. O status administrativo da máquina não é automaticamente sobrescrito por alerta de sensor.
7. Execute `php tests/run.php`, `node --test tests/js/*.test.mjs` e os comandos de lint/análise descritos no README. Execute também a suíte Python do gerador. Verifique compatibilidade do executável disponível em Releases antes de distribuir, ou use o Python fonte.

## Limitações
Os intervalos de polling são nominais, sem medição integrada. O histórico atualiza automaticamente a primeira página; páginas seguintes não se deslocam. Busca remota de máquinas pode requerer reaplicar o filtro para incluir novos cadastros. O monitor exibe até 300 leituras e os limites atuais do cadastro; não é histórico de versões dos limites. O snapshot periódico consulta listas da organização, devendo ser medido em grandes instalações. A confirmação utiliza SMS, com risco de SIM swap; recomenda-se avaliar TOTP/WebAuthn no futuro. A resposta de reset é genérica, mas diferenças de latência na entrega síncrona são risco residual. Antes de produção, revisar proteção e retenção de dados pessoais, inclusive registros anteriores de auditoria e dados de destino, além de homologar a entrega e o acesso concorrente. Não houve teste integrado com banco, navegador ou provedor nesta execução.

## Validação isolada executada
PHP 8.4 CLI: 8/8 verificações dos métodos de validação copiados de AccountSecurity.php, com exceção substituta; não corresponde à suíte PHP completa. JavaScript: 4/4 verificações da função chartHtml e escape h extraídas do código da branch, sem DOM/navegador. Não houve execução integrada nem confirmação de CI. O ambiente não dispõe de pdo_mysql, cURL e servidor MySQL; a clonagem direta também não estava disponível.


## Envio real de e-mail no XAMPP (modo híbrido)

1. Execute PREPARAR_TESTE.bat na versão atualizada, usando o banco gerenciado existente. Não importe SQL.
2. Abra CONFIGURAR_NOTIFICACOES.bat e escolha 1. Confirme o remetente verificado no Brevo e um endereço real de teste sob seu controle. Confirme SIM e cole a chave API na entrada oculta.
3. Se a API aceitar o envio, o configurador salva as credenciais em arquivo JSON privado por chave da instalação, em XAMPP/senseguard-local-test (fora de htdocs). A chave não vai para Git, argumentos de processo ou logs. O arquivo contém segredo em texto legível pelo PHP: restrinja permissões NTFS ao operador/Apache, não compartilhe, não envie backups desse diretório. Não é cofre criptografado.
4. Confira a caixa de entrada, spam e logs transacionais no Brevo. Use uma conta de teste com e-mail real para validar confirmação, reset e aviso de troca de senha; códigos SMS continuam em mensagens/*.txt. Não use endereços fictícios do gerador para envio real.
5. Para retornar ao modo totalmente simulado, abra o mesmo BAT, escolha 2 e confirme SIM. Isso remove somente a configuração local do Brevo; não revoga a chave no provedor. Não modifica banco, senhas ou configuração de autenticação.
6. Novos downloads que reutilizam a mesma chave de instalação reaproveitam a configuração. Uma reinstalação com nova chave exige configurar novamente. Proteja ou remova arquivos antigos quando não forem necessários.

Apenas o modo local development com transporte legado file usa o arquivo privado. Em produção configure SENSEGUARD_EMAIL_TRANSPORT=brevo e SENSEGUARD_SMS_TRANSPORT=twilio e as variáveis de ambiente de cada provedor; file continua proibido em produção. Variáveis explícitas de transporte prevalecem sobre o arquivo local. O template HTML é autocontido, sem rastreadores ou recursos externos inseridos pelo aplicativo; o conteúdo é enviado como htmlContent, sem combinar os tipos de corpo da API. O Brevo pode alterar o remetente Gmail ou restringir envios conforme sua política. API aceitar não equivale a entrega. A chave restrita deve permitir e-mails transacionais. Se falhar, consulte o código HTTP no log do PHP e os logs do Brevo; não compartilhe chaves ou códigos. Não desative verificação TLS. O script usa PowerShell com política RemoteSigned (se o Windows bloquear arquivo baixado, revise a origem e desbloqueie somente o arquivo verificado pelas propriedades; não altere a política global). A integração Twilio real ainda exige conta e configuração; não é ativada pelo configurador atual.
