# Instalação de teste por duplo clique (Windows/XAMPP)

1. Baixe a versão e extraia a pasta dentro de htdocs do XAMPP. Inicie Apache e MySQL no painel do XAMPP.
2. Na pasta SenseGuard_PI, dê duplo clique em PREPARAR_TESTE.bat. Confirme digitando SIM na janela.
3. Abra o endereço indicado pelo assistente no navegador. Na primeira instalação, use admin.teste@senseguard.local / SenseGuard@123.
4. Para testar e-mail e SMS, abra a pasta de mensagens informada pelo assistente (fora de htdocs). Os códigos são simulados, não enviados por provedores reais.
5. Em um novo download, extraia em uma pasta nova, execute o mesmo .bat e confirme. O assistente reutiliza exclusivamente o banco que ele próprio criou, mantém a chave de segurança, preserva as contas e gera backup antes de aplicar migrations pendentes. Se não há migrations, não as reaplica.

## Proteções e limites
- O assistente é CLI e não é um instalador web. Não inicia serviços automaticamente, não altera o httpd.conf nem o PATH, não baixa dependências, não exclui bancos e não modifica o banco senseguard.
- Usa apenas XAMPP padrão (localhost:3306, root sem senha, Apache na porta 80 para o endereço sugerido). Com configuração personalizada, use o procedimento manual. PHP 8.1+, pdo_mysql e proc_open são necessários.
- Cria senseguard_teste ou senseguard_homologacao somente se o nome estiver livre. Nunca adota banco existente sem o marcador e registro privado correspondentes. Se ambos estiverem ocupados, interrompe. Não renomeie/exclua bancos para contornar a verificação.
- O registro local, chave, mensagens e backups ficam em XAMPP/senseguard-local-test, fora do htdocs. Proteja a pasta com permissões NTFS adequadas ao operador e Apache; não publique nem compartilhe. Não apague o registro enquanto usar o banco. O config.local.php gerado é ignorado pelo Git. Configuração manual existente não é sobrescrita.
- O config gerado exige requisições loopback e Host local, modo development e transporte file. Não use em produção, não exponha por proxy, túnel ou rede. A senha inicial de demonstração é pública e deve ser alterada para qualquer teste com acesso compartilhado.
- O backup utiliza mysqldump em banco de teste; pause o gerador e outras escritas antes da atualização. Não há restauração automática: se o DDL falhar, o assistente bloqueia nova execução no banco marcado como incompleto para evitar repetir alterações parciais. Revise o erro, backup e banco antes de prosseguir. Não há downgrade automático. Se o instalador falhar antes de concluir a primeira instalação, pode deixar banco/configuração parcial; nenhum dado é apagado.
- Não abre o navegador automaticamente; apresenta o URL. Se Apache usar outra porta, ajuste o endereço. O gerador Python continua independente.
- Instalação integrada no Windows/XAMPP precisa ser homologada. A simulação de mensagens não comprova entrega real.

## Gerador opcional
Na pasta irmã SenseGuard-Data-Generator, dê duplo clique em ABRIR_GERADOR.bat. Python 3.12/3.13 com Tkinter deve estar instalado; o primeiro preparo pode exigir internet. Informe o banco exibido pelo instalador e valide a conexão. A instalação e a simulação real ainda precisam ser testadas no Windows. Se já configurou SetEnv para os códigos em uma tentativa anterior, remova somente as diretivas conflitantes referentes a esta instalação de teste e reinicie o Apache; o config gerado verifica conflitos.

Validação isolada (PHP 8.4 CLI e servidor embutido em Linux): a função sgConfig copiada do código gerou um arquivo válido no php -l; 6 verificações passaram (banco, ambiente, chave, transporte, caminho com espaços/apóstrofo e senha do seed). Quatro requisições HTTP locais passaram (localhost e 127.0.0.1 aceitos; dois Hosts externos rejeitados). Não houve execução integral do instalador, BAT, Apache, MySQL/MariaDB, backup, atualização real ou gerador no Windows. O ambiente de validação não tem pdo_mysql. Antes de atualizar, feche outras cópias do SenseGuard e pause o gerador; utilize somente a versão nova com o banco atualizado.
