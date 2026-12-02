"""Catálogo sintético de textos, sem importar cadastros de pessoas ou empresas reais."""
from itertools import product
from random import SystemRandom
from unicodedata import normalize

RNG = SystemRandom()
FIRST_NAMES = (
    'Ana', 'Beatriz', 'Bruna', 'Camila', 'Carla', 'Carolina', 'Cláudia',
    'Daniela', 'Fernanda', 'Gabriela', 'Helena', 'Isabela', 'Juliana',
    'Larissa', 'Letícia', 'Luana', 'Mariana', 'Patrícia', 'Renata', 'Sofia',
    'André', 'Bruno', 'Carlos', 'Daniel', 'Diego', 'Eduardo', 'Felipe',
    'Fernando', 'Gabriel', 'Gustavo', 'Henrique', 'João', 'José', 'Lucas',
    'Marcelo', 'Marcos', 'Mateus', 'Paulo', 'Rafael', 'Ricardo', 'Rodrigo',
    'Thiago', 'Vinícius', 'Vitor',
)
SURNAMES = (
    'Almeida', 'Alves', 'Andrade', 'Barbosa', 'Batista', 'Cardoso',
    'Carvalho', 'Castro', 'Costa', 'Dias', 'Duarte', 'Ferreira', 'Freitas',
    'Gomes', 'Lima', 'Lopes', 'Martins', 'Mendes', 'Moreira', 'Nascimento',
    'Oliveira', 'Pereira', 'Ramos', 'Ribeiro', 'Rocha', 'Santana',
    'Santos', 'Silva', 'Souza', 'Teixeira', 'Vieira',
)
COMPANY_NAMES = (
    'Vale Norte', 'Serra Azul', 'Campo Novo', 'Rio Claro', 'Ponte Alta',
    'Santa Aurora', 'Vila Verde', 'Monte Belo', 'Nova Serra', 'Horizonte',
    'Pontal', 'Boa Vista', 'Costa Verde', 'Santa Clara', 'Alto Vale',
    'Parque Sul', 'Pedra Branca', 'Nova Esperança', 'Bela Serra', 'Jardim Sul',
)
COMPANY_SECTORS = (
    'Metalúrgica', 'Componentes', 'Embalagens', 'Equipamentos',
    'Usinagem', 'Sistemas Industriais', 'Produtos Plásticos',
    'Serviços Industriais', 'Mecânica', 'Transportes',
)


def slug(name):
    return '.'.join(normalize('NFKD', name).encode('ascii', 'ignore').decode().lower().split())


def company_names(count):
    return RNG.sample([f'{name} {sector}' for name, sector in product(COMPANY_NAMES, COMPANY_SECTORS)], count)


def person_names(count):
    return RNG.sample([f'{first} {last}' for first, last in product(FIRST_NAMES, SURNAMES)], count)


# Tipo -> tag operacional, pares modelo/fabricante ilustrativos, locais usuais.
ASSET_TEXT = {
    'Compressor': ('CP', (('CA-25', 'Arvex'), ('CA-40', 'Arvex'), ('PA-30', 'Pneumora')), ('Casa de compressores', 'Central de utilidades', 'Sala de máquinas')),
    'Motor elétrico': ('ME', (('ME-75', 'Eletrovale'), ('ME-150', 'Eletrovale'), ('EM-90', 'Motrix')), ('Linha de produção 1', 'Linha de produção 2', 'Área de acionamentos')),
    'Bomba centrífuga': ('BC', (('BC-50', 'Hidrovex'), ('BC-80', 'Hidrovex'), ('HP-65', 'Fluxora')), ('Casa de bombas', 'Estação de água', 'Área de processo')),
    'Ventilador industrial': ('VI', (('VI-400', 'Ventora'), ('VI-630', 'Ventora'), ('AX-500', 'Aeroflux')), ('Área de ventilação', 'Galpão de produção', 'Central de utilidades')),
    'Transportador': ('TR', (('TR-600', 'Moventis'), ('TR-800', 'Moventis'), ('TC-500', 'Mecatron Vale')), ('Linha de montagem', 'Área de expedição', 'Linha de embalagem')),
    'Redutor': ('RD', (('RD-63', 'Engrenova'), ('RD-90', 'Engrenova'), ('RX-120', 'Mecatron Vale')), ('Área de acionamentos', 'Linha de produção 1', 'Linha de produção 2')),
}
MODEL_MANUFACTURERS = {
    model: maker for _, variants, _ in ASSET_TEXT.values() for model, maker in variants
}
SENSOR_LABELS = {
    'temperatura': 'Temperatura', 'vibracao': 'Vibração',
    'pressao': 'Pressão', 'corrente': 'Corrente',
    'umidade': 'Umidade', 'rpm': 'Rotação',
}


def asset_labels(kind, number):
    prefix, variants, locations = ASSET_TEXT[kind]
    model, _ = RNG.choice(variants)
    return f'{kind} {prefix}-{number:04d}', model, RNG.choice(locations)


# Atividades sintéticas, sem afirmar que uma falha foi realmente constatada.
ORDER_TASKS = {
    'preventiva': (
        ('Inspeção de fixações', 'Verificar parafusos, suportes e pontos de fixação do equipamento.'),
        ('Limpeza do equipamento', 'Remover resíduos acumulados e conferir as condições de acesso.'),
        ('Revisão periódica', 'Executar a inspeção prevista no plano de manutenção.'),
        ('Inspeção de proteções', 'Verificar a integridade e a fixação das proteções.'),
        ('Verificação de conexões', 'Inspecionar conexões e identificar sinais de desgaste ou folga.'),
        ('Inspeção de componentes', 'Verificar o estado geral dos componentes acessíveis.'),
        ('Revisão de lubrificação', 'Conferir os pontos de lubrificação previstos no plano do equipamento.'),
        ('Limpeza da área de trabalho', 'Retirar resíduos e conferir os acessos de manutenção.'),
        ('Verificação de folgas', 'Inspecionar folgas nos pontos previstos pelo fabricante.'),
        ('Inspeção de suportes', 'Conferir suportes, bases e condições de montagem.'),
        ('Revisão dos pontos de inspeção', 'Verificar os itens do roteiro de inspeção de rotina.'),
        ('Teste de funcionamento', 'Verificar o funcionamento após a inspeção programada.'),
        ('Inspeção de desgaste', 'Identificar sinais de desgaste e registrar necessidades de troca.'),
        ('Revisão de identificação', 'Conferir etiquetas, sinalização e identificação dos componentes.'),
        ('Verificação de vedação', 'Inspecionar os pontos de vedação aplicáveis ao equipamento.'),
        ('Inspeção das condições de operação', 'Conferir as condições gerais conforme o plano.'),
    ),
    'preditiva': (
        ('Análise de vibração', 'Comparar os níveis de vibração com o histórico do equipamento.'),
        ('Monitoramento de temperatura', 'Avaliar a evolução da temperatura e possíveis desvios.'),
        ('Análise de tendência', 'Revisar a série histórica de medições e identificar mudanças.'),
        ('Inspeção termográfica', 'Avaliar pontos de aquecimento e registrar diferenças.'),
        ('Avaliação de ruído', 'Comparar o ruído com as condições habituais de operação.'),
        ('Análise de desempenho', 'Comparar indicadores com as referências do equipamento.'),
        ('Avaliação de desgaste', 'Verificar tendências de desgaste dos componentes monitorados.'),
        ('Análise de carga', 'Avaliar variações de carga durante a operação normal.'),
        ('Revisão do histórico de alertas', 'Analisar ocorrências e recorrências de alertas registrados.'),
        ('Inspeção de condição', 'Avaliar sinais de degradação e necessidade de acompanhamento.'),
        ('Análise de estabilidade', 'Verificar variações nas medições em condições semelhantes.'),
        ('Avaliação de pontos críticos', 'Acompanhar as tendências dos pontos críticos de monitoramento.'),
        ('Comparação de medições', 'Comparar medições recentes com a referência histórica.'),
        ('Avaliação de eficiência', 'Verificar possíveis perdas de desempenho ao longo do tempo.'),
        ('Análise de anomalias', 'Investigar desvios recorrentes nas medições do equipamento.'),
        ('Revisão de tendência térmica', 'Acompanhar a evolução térmica e registrar mudanças.'),
    ),
    'corretiva': (
        ('Correção de fixação', 'Avaliar a fixação e corrigir os pontos que apresentarem folga.'),
        ('Investigação de ruído anormal', 'Identificar a origem do ruído e corrigir a causa encontrada.'),
        ('Reparo de componente', 'Diagnosticar o defeito e avaliar a necessidade de reparo ou troca.'),
        ('Correção de vibração', 'Investigar a vibração excessiva e corrigir a anomalia identificada.'),
        ('Reparo de proteção', 'Avaliar a proteção danificada e restabelecer suas condições de uso.'),
        ('Correção de aquecimento', 'Investigar a causa do aquecimento e corrigir o desvio encontrado.'),
        ('Reparo de conexão', 'Identificar a conexão defeituosa e restabelecer sua integridade.'),
        ('Substituição de componente', 'Confirmar o defeito e substituir o componente quando necessário.'),
        ('Correção de folga', 'Localizar a folga e avaliar o ajuste previsto pelo fabricante.'),
        ('Reparo de suporte', 'Avaliar o suporte e corrigir danos ou problemas de fixação.'),
        ('Correção de desalinhamento', 'Verificar o alinhamento e corrigir o desvio conforme o procedimento.'),
        ('Falha de funcionamento', 'Diagnosticar a falha relatada e restabelecer o funcionamento.'),
        ('Reparo de vedação', 'Identificar a perda de vedação e reparar quando aplicável.'),
        ('Correção de perda de desempenho', 'Investigar a queda de desempenho e corrigir sua causa.'),
        ('Reparo de montagem', 'Inspecionar a montagem e corrigir componentes fora de posição.'),
        ('Diagnóstico de parada', 'Investigar a causa da parada e definir a intervenção necessária.'),
    ),
}


def order_catalogs():
    return {kind: RNG.sample(tasks, len(tasks)) for kind, tasks in ORDER_TASKS.items()}


def unique_order_title(title, machine, used):
    candidate = title
    if candidate in used:
        candidate = f'{title} - Equip. {machine}'
        number = 2
        while candidate in used:
            candidate = f'{title} - Equip. {machine} ({number})'
            number += 1
    used.add(candidate)
    return candidate
