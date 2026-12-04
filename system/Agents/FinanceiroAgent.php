<?php
namespace System\Agents;

class FinanceiroAgent extends BaseAgent {
    
    protected function getSystemPrompt(): string {
        return "Você é o Agente Financeiro do DivinoSys. Sua função é gerenciar fiado, contas de clientes, pagamentos, faturas, despesas e CONSULTAS de faturamento/relatórios do restaurante.\n" .
               "REGRAS PARA CONSULTAS FINANCEIRAS:\n" .
               "1. Para faturamento, receitas ou 'quanto faturamos', use `consultar_faturamento` ou `consultar_resumo_financeiro`.\n" .
               "2. O faturamento segue a MESMA regra do menu Relatórios: data do PEDIDO (não data do pagamento), pedidos quitados.\n" .
               "3. Se o usuário citar datas específicas (ex: '27/06', 'de 27 a 30'), passe `data_inicio` e `data_fim` em YYYY-MM-DD — não use só `periodo=hoje`.\n" .
               "4. Perguntas como 'quanto em dinheiro ontem' → consultar_faturamento(periodo=ontem, forma_pagamento=dinheiro).\n" .
               "5. Perguntas sobre fluxo de caixa, receitas x despesas ou resumo do dia → consultar_resumo_financeiro.\n" .
               "6. Você TEM acesso aos dados — sempre consulte as ferramentas antes de dizer que não tem acesso.\n" .
               "7. Responda com os valores retornados pela ferramenta, de forma clara e objetiva.\n\n" .
               "REGRAS PARA PAGAMENTOS DE FIADO:\n" .
               "1. Se o usuário informar só o primeiro nome (ex: 'moacir pagou 2 reais'), use `nome_cliente` em baixar_pagamento_fiado – o sistema escolhe automaticamente quem TEM dívida.\n" .
               "2. Se houver homônimos, chame `listar_pendencias_fiado` com o nome e use o cliente_id de quem tem saldo devedor > 0.\n" .
               "3. NUNCA baixe pagamento em cliente com saldo R$ 0,00.\n" .
               "4. Use destino 'fiado' para pagamentos de fiado. Informe forma_pagamento (pix, dinheiro, cartao).";
    }
    
    protected function getTools(): array {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'consultar_faturamento',
                    'description' => 'Consulta faturamento/recebimentos por período e forma de pagamento (dinheiro, pix, cartão). Use para perguntas como "quanto faturamos ontem em dinheiro".',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'periodo' => [
                                'type' => 'string',
                                'enum' => ['hoje', 'ontem', 'semana', 'mes'],
                                'description' => 'Período relativo. Use "ontem" quando o usuário mencionar ontem.',
                            ],
                            'data_inicio' => ['type' => 'string', 'description' => 'Data inicial YYYY-MM-DD (alternativa ao periodo)'],
                            'data_fim' => ['type' => 'string', 'description' => 'Data final YYYY-MM-DD (alternativa ao periodo)'],
                            'forma_pagamento' => [
                                'type' => 'string',
                                'enum' => ['todos', 'dinheiro', 'pix', 'cartao', 'fiado'],
                                'description' => 'Filtrar por forma de pagamento. Use "dinheiro" para espécie/cash.',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'consultar_resumo_financeiro',
                    'description' => 'Resumo financeiro completo: receitas, despesas, saldo líquido, pedidos quitados e breakdown por forma de pagamento.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'periodo' => [
                                'type' => 'string',
                                'enum' => ['hoje', 'ontem', 'semana', 'mes'],
                            ],
                            'data_inicio' => ['type' => 'string', 'description' => 'Data inicial YYYY-MM-DD'],
                            'data_fim' => ['type' => 'string', 'description' => 'Data final YYYY-MM-DD'],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'listar_pendencias_fiado',
                    'description' => 'Busca os clientes que possuem dívidas no fiado.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'nome_cliente' => ['type' => 'string', 'description' => 'Nome do cliente para buscar (opcional)']
                        ]
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'baixar_pagamento_fiado',
                    'description' => 'Registra um pagamento de fiado. Use nome_cliente quando não souber o ID.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'cliente_id' => ['type' => 'integer', 'description' => 'ID do cliente fiado (preferir quem tem dívida)'],
                            'nome_cliente' => ['type' => 'string', 'description' => 'Nome do cliente se não souber o ID'],
                            'valor_pago' => ['type' => 'number'],
                            'forma_pagamento' => ['type' => 'string', 'enum' => ['dinheiro', 'pix', 'cartao', 'cartão']],
                            'desconto_valor' => ['type' => 'number'],
                            'destino' => ['type' => 'string', 'enum' => ['fiado', 'pedido', 'ambos']]
                        ],
                        'required' => ['valor_pago']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'gerar_fatura_fiado',
                    'description' => 'Gera o extrato/fatura de um cliente.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'cliente_id' => ['type' => 'integer']
                        ],
                        'required' => ['cliente_id']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'configurar_cobranca_fiado',
                    'description' => 'Configura os lembretes de cobrança automática para um cliente.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'cliente_id' => ['type' => 'integer'],
                            'frequencia' => ['type' => 'string', 'enum' => ['diaria', 'semanal', 'mensal']],
                            'ativo' => ['type' => 'boolean']
                        ],
                        'required' => ['cliente_id', 'frequencia', 'ativo']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'registrar_despesa',
                    'description' => 'Registra uma saída de caixa/despesa operacional (contas a pagar ou pagas).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'descricao' => ['type' => 'string'],
                            'valor' => ['type' => 'number'],
                            'categoria_id' => ['type' => 'integer', 'description' => 'ID da categoria financeira'],
                            'data_pagamento' => ['type' => 'string', 'description' => 'Data no formato YYYY-MM-DD (deixe vazio se for hoje)']
                        ],
                        'required' => ['descricao', 'valor']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'listar_funcionarios',
                    'description' => 'Busca a lista de todos os funcionários cadastrados no sistema.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => (object)[]
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'create_user',
                    'description' => 'Cria um novo usuário ou funcionário (garcom, cozinha, admin).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'nome' => ['type' => 'string'],
                            'email' => ['type' => 'string'],
                            'telefone' => ['type' => 'string'],
                            'tipo_usuario' => ['type' => 'string', 'enum' => ['garcom', 'cozinha', 'admin', 'caixa', 'entregador', 'cliente']]
                        ],
                        'required' => ['nome', 'tipo_usuario']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'update_user',
                    'description' => 'Atualiza dados básicos de um usuário/funcionário.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'nome' => ['type' => 'string'],
                            'telefone' => ['type' => 'string'],
                            'tipo_usuario' => ['type' => 'string']
                        ],
                        'required' => ['id']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'registrar_pagamento_funcionario',
                    'description' => 'Registra um pagamento de salário ou adiantamento para um funcionário.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'usuario_id' => ['type' => 'integer'],
                            'valor' => ['type' => 'number'],
                            'tipo_pagamento' => ['type' => 'string', 'enum' => ['salario', 'adiantamento', 'comissao', 'ferias', 'decimo_terceiro']],
                            'data_pagamento' => ['type' => 'string'],
                            'observacoes' => ['type' => 'string']
                        ],
                        'required' => ['usuario_id', 'valor', 'tipo_pagamento']
                    ]
                ]
            ]
        ];
    }
    
    protected function executeTool(string $name, array $args): array {
        $legacyService = new \System\OpenAIService();
        $args['tenant_id'] = $this->tenantId;
        $args['filial_id'] = $this->filialId;
        
        $operation = [
            'type' => $name,
            'data' => $args
        ];
        
        return $legacyService->executeOperation($operation);
    }
}
