SCORE7 FULL - INSTALAÇÃO

1) Extrai a pasta para:
C:\xampp\htdocs\score7_full

2) Liga Apache e MySQL no XAMPP.

3) Abre no navegador:
http://localhost/score7_full/login.php

A app cria automaticamente:
- a base de dados score7_full
- as tabelas necessárias
- o utilizador admin

LOGIN PADRÃO
Utilizador: admin
Palavra-passe: admin123

FUNCIONALIDADES INCLUÍDAS
- painel admin com login
- criação de torneios
- formatos automáticos para 8, 16, 24 e 32 equipas
- grupos automáticos
- jogos da fase de grupos automáticos
- classificação automática
- 24 equipas com melhores 4 terceiros
- fase eliminatória automática
- progressão automática até à final
- upload de capa do torneio
- upload de logos das equipas
- página pública partilhável por link

LINK PÚBLICO
Cada torneio tem um slug próprio:
http://localhost/score7_full/public_tournament.php?slug=nome-do-torneio

NOTAS
- Na eliminatória não são permitidos empates.
- A app usa MySQL com as credenciais padrão do XAMPP:
  host=localhost
  user=root
  password=vazia

SE O MYSQL DO TEU XAMPP TIVER PASSWORD
Edita o ficheiro config.php e muda DB_PASS.

SE QUISERES METER ISTO MAIS PARECIDO AO SCORE7
- melhorar visual do bracket
- adicionar calendário
- drag and drop de equipas
- gestão de jogadores e estatísticas individuais
- múltiplos admins
