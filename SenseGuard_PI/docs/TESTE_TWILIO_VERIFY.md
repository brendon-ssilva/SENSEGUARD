# Pré-validação da API Twilio Verify (trial)

Antes de ativar SMS real em autenticação, execute TESTAR_TWILIO.bat na pasta SenseGuard_PI. Use Account SID (AC), Service SID (VA) copiado de Try out Verify, API Key SID (SK), API Key Secret e telefone previamente verificado em formato +55... . A chave restrita precisa permitir Create em Verification e Verification Check. Digite SIM para autorizar um SMS de teste, depois informe o código recebido. A chave e o código são lidos com entrada oculta e repassados ao PHP por stdin, sem gravação em arquivo nem argumentos de processo. O teste verifica a resposta da API (conta, serviço, destino, canal, SID e status approved). Não altera banco, configuração Brevo, modo de SMS ou fluxos de autenticação.

O teste usa recursos da conta experimental; não faz upgrade. Se houver erro HTTP, anote apenas status e código Twilio (não compartilhe dados sensíveis). A documentação trial permite To e Code no VerificationCheck; o teste também confere o SID retornado. A API poderá aplicar restrições adicionais do trial. Não há garantia de entrega sem executar com as credenciais reais. Uma aprovação pelo console não comprova autenticação pela chave restrita. Não utilize o mesmo telefone em verificações paralelas no console durante o teste.

Se Windows bloquear testar-twilio.ps1, confirme origem e conteúdo e desbloqueie apenas esse script pelas propriedades do arquivo, sem alterar a política global. O BAT usa RemoteSigned. PHP 8.1+ com cURL e certificados TLS válidos é necessário. Testes unitários de formato adicionados, sem chamadas externas.

Documentação oficial: https://www.twilio.com/docs/usage/trials/try-out-verify e https://www.twilio.com/docs/verify/api/verification-check .

A ativação do Verify no sistema ainda não foi realizada. Ela requer vinculação de desafio, usuário, finalidade, destino, SID, validade e proteção contra reutilização e concorrência. O modo de simulação atual permanece intacto.
