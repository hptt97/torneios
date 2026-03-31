SCORE7 MYSQL

INSTALAÇÃO
1. Extrai a pasta para:
   C:\xampp\htdocs\score7_mysql

2. Liga Apache e MySQL no XAMPP

3. Abre:
   http://localhost/score7_mysql/login.php

LOGIN
- utilizador: admin
- palavra-passe: admin123

IMPORTANTE
- esta versão cria automaticamente a base de dados "score7_mysql" e as tabelas quando abres o projeto
- o utilizador MySQL por defeito é root sem password
- se no teu XAMPP tens password no MySQL, edita o ficheiro config.php

O QUE ESTA VERSÃO JÁ TEM
- MySQL real
- login admin
- criar torneio
- suporte 8, 16, 24 e 32 equipas
- grupos automáticos
- jogos da fase de grupos automáticos
- classificação automática
- melhores terceiros no formato de 24 equipas
- eliminatória automática
- bracket visual
- overview mais limpo
- página pública por link
- logos das equipas
- capa do torneio

NOTAS
- o visual está mais próximo do estilo que pediste, mas não é cópia exata do Score7
- em jogos da eliminatória, evita empate porque esta versão não tem ainda penáltis


NOVIDADES V2
- separador Configurações dentro do torneio
- alterar pontuação (vitória/empate/derrota)
- alterar número de voltas da fase de grupos
- alterar seed da primeira ronda eliminatória
- alterar modo de colocações


VERSÃO V3
- escolha real do número de grupos
- o utilizador pode selecionar os grupos que quiser dentro das opções válidas para cada total de equipas
- ao guardar configurações, o sistema regenera grupos, jogos e eliminatória
- correção do tournament.php para evitar erros de parse
