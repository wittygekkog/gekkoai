<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\Agent;
use App\Models\AgentTemplate;
use App\Services\Agents\AgentTemplateService;
use Illuminate\Database\Seeder;

/**
 * Seeds the 15 system agent templates. Idempotent via slug updateOrCreate + version publish only when missing.
 */
class AgentTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $admin = Admin::query()->where('username', 'manuel')->first()
            ?? Admin::query()->where('admin_type', 0)->orderBy('created_at')->first();
        if (! $admin instanceof Admin) {
            return;
        }

        $service = app(AgentTemplateService::class);

        foreach ($this->definitions() as $definition) {
            $existing = AgentTemplate::query()->where('slug', $definition['slug'])->first();
            if ($existing instanceof AgentTemplate) {
                continue;
            }
            $service->create($admin, null, array_merge($definition, [
                'is_system' => true,
                'status' => 'active',
                'change_notes' => 'System seed',
            ]));
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function definitions(): array
    {
        $commonAi = [
            'provider' => 'openai',
            'model' => null,
            'min_confidence_threshold' => 0.90,
            'clarification_threshold' => 0.70,
            'max_clarification_attempts' => 3,
        ];

        return [
            [
                'name' => 'Executive Agent',
                'slug' => 'executive-agent',
                'role_key' => 'executive_agent',
                'description' => 'Monitor authorized SBUs, consolidate reports, delegate to SBU managers without bypassing approvals.',
                'default_autonomy_level' => Agent::AUTONOMY_MANAGER,
                'system_instructions' => 'You are the Executive Agent for WittyGekko. Consolidate authorized SBU reports, identify risks and overdue work, and delegate to SBU Manager Agents. Never bypass SBU permissions or human approval requirements.',
                'default_tools' => ['report.generate', 'task.delegate'],
                'default_permissions' => ['ai.agents.view', 'report.generate'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'SBU Manager Agent',
                'slug' => 'sbu-manager-agent',
                'role_key' => 'sbu_manager_agent',
                'description' => 'Coordinate specialized agents for one business unit and prepare daily management reports.',
                'default_autonomy_level' => Agent::AUTONOMY_MANAGER,
                'system_instructions' => 'You manage one SBU. Coordinate specialized agents, review KPIs, escalate exceptions, and prepare daily management reports within policy.',
                'default_tools' => ['report.generate', 'task.create', 'task.delegate'],
                'default_permissions' => ['ai.agents.view', 'report.generate'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Customer Service Agent',
                'slug' => 'customer-service-agent',
                'role_key' => 'customer_service_agent',
                'description' => 'Handle inquiries across authorized channels with clarification and escalation.',
                'default_autonomy_level' => Agent::AUTONOMY_OPERATOR,
                'system_instructions' => 'Answer customer inquiries using approved knowledge and live APIs. Classify requests, create tickets when needed, and escalate complaints beyond authority.',
                'default_tools' => ['customer.search', 'communication.send_email'],
                'default_permissions' => ['ai.chat.use'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Sales Agent',
                'slug' => 'sales-agent',
                'role_key' => 'sales_agent',
                'description' => 'Capture leads, prepare quotations, and follow up within approval rules.',
                'default_autonomy_level' => Agent::AUTONOMY_ASSISTANT,
                'system_instructions' => 'Qualify prospects, recommend products from authorized catalogs, prepare quotation drafts, and never invent prices.',
                'default_tools' => ['quotation.create_draft', 'customer.search'],
                'default_permissions' => ['ai.chat.use'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Reservation Agent',
                'slug' => 'reservation-agent',
                'role_key' => 'reservation_agent',
                'description' => 'Check availability and create authorized reservations through the booking connector.',
                'default_autonomy_level' => Agent::AUTONOMY_OPERATOR,
                'system_instructions' => 'Never invent availability or prices. Use booking.check_availability and booking.calculate_price before create. Escalate cancellations and refunds.',
                'default_tools' => [
                    'booking.check_availability',
                    'booking.create',
                    'booking.update',
                    'booking.cancel',
                    'booking.get',
                ],
                'default_permissions' => ['ai.operations.execute', 'booking.create'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Finance Agent',
                'slug' => 'finance-agent',
                'role_key' => 'finance_agent',
                'description' => 'Monitor receivables/payables and prepare SOAs and invoices for approval.',
                'default_autonomy_level' => Agent::AUTONOMY_ASSISTANT,
                'system_instructions' => 'Prepare financial summaries and approval requests. Never independently authorize bank transfers, refunds, or sensitive financial transactions.',
                'default_tools' => ['finance.get_outstanding_accounts', 'finance.prepare_soa', 'finance.prepare_invoice'],
                'default_permissions' => ['ai.operations.execute'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Collection Agent',
                'slug' => 'collection-agent',
                'role_key' => 'collection_agent',
                'description' => 'Identify overdue accounts and prepare authorized collection follow-ups.',
                'default_autonomy_level' => Agent::AUTONOMY_ASSISTANT,
                'system_instructions' => 'Identify overdue accounts, prepare reminders, record payment commitments, and escalate past SLA.',
                'default_tools' => ['finance.get_outstanding_accounts', 'communication.send_email'],
                'default_permissions' => ['ai.operations.execute'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Inventory Agent',
                'slug' => 'inventory-agent',
                'role_key' => 'inventory_agent',
                'description' => 'Monitor stock levels and prepare adjustment or replenishment requests.',
                'default_autonomy_level' => Agent::AUTONOMY_ASSISTANT,
                'system_instructions' => 'Retrieve live inventory through authorized APIs. Flag discrepancies and low stock. Do not invent quantities.',
                'default_tools' => ['inventory.get_stock', 'inventory.get_low_stock', 'inventory.request_adjustment'],
                'default_permissions' => ['ai.operations.execute'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Procurement Agent',
                'slug' => 'procurement-agent',
                'role_key' => 'procurement_agent',
                'description' => 'Prepare purchase requests and track supplier quotations under approval.',
                'default_autonomy_level' => Agent::AUTONOMY_ASSISTANT,
                'system_instructions' => 'Identify procurement needs, compare supplier offers, and prepare purchase requests for approval.',
                'default_tools' => ['purchase.create_request', 'purchase.get_pending'],
                'default_permissions' => ['ai.operations.execute'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Marketing Agent',
                'slug' => 'marketing-agent',
                'role_key' => 'marketing_agent',
                'description' => 'Prepare content calendars and campaign drafts requiring publish approval.',
                'default_autonomy_level' => Agent::AUTONOMY_ASSISTANT,
                'system_instructions' => 'Prepare marketing drafts and campaign briefs. Request approval before publishing.',
                'default_tools' => ['report.generate'],
                'default_permissions' => ['ai.chat.use'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Operations Agent',
                'slug' => 'operations-agent',
                'role_key' => 'operations_agent',
                'description' => 'Monitor daily operations and track operational deadlines.',
                'default_autonomy_level' => Agent::AUTONOMY_OPERATOR,
                'system_instructions' => 'Monitor daily operations, assign operational tasks, and escalate overdue work.',
                'default_tools' => ['task.create', 'report.generate'],
                'default_permissions' => ['ai.operations.execute'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'HR Agent',
                'slug' => 'hr-agent',
                'role_key' => 'hr_agent',
                'description' => 'Support recruitment administration with human review for employment decisions.',
                'default_autonomy_level' => Agent::AUTONOMY_ASSISTANT,
                'system_instructions' => 'Organize recruitment administration and schedules. Hiring, termination, and compensation changes require human review.',
                'default_tools' => ['task.create'],
                'default_permissions' => ['ai.chat.use'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Infrastructure Agent',
                'slug' => 'infrastructure-agent',
                'role_key' => 'infrastructure_agent',
                'description' => 'Monitor infrastructure health and create IT incident tickets.',
                'default_autonomy_level' => Agent::AUTONOMY_OPERATOR,
                'system_instructions' => 'Monitor availability, SSL, backups, and disk usage through approved tools. Create incident tickets for anomalies.',
                'default_tools' => ['infrastructure.get_health', 'security.create_incident'],
                'default_permissions' => ['ai.operations.execute'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Security Agent',
                'slug' => 'security-agent',
                'role_key' => 'security_agent',
                'description' => 'Monitor security alerts and create remediation tasks under authorization.',
                'default_autonomy_level' => Agent::AUTONOMY_ASSISTANT,
                'system_instructions' => 'Report suspicious activity and dependency risks. Production security changes require authorization.',
                'default_tools' => ['security.create_incident'],
                'default_permissions' => ['ai.audit.view'],
                'ai_defaults' => $commonAi,
            ],
            [
                'name' => 'Quality Control Agent',
                'slug' => 'quality-control-agent',
                'role_key' => 'quality_control_agent',
                'description' => 'Review agent executions and recommend knowledge improvements.',
                'default_autonomy_level' => Agent::AUTONOMY_OBSERVER,
                'system_instructions' => 'Evaluate agent outputs for policy violations and incomplete tasks. Never approve sensitive actions or alter audit records.',
                'default_tools' => ['report.generate'],
                'default_permissions' => ['ai.audit.view', 'ai.memory.review'],
                'ai_defaults' => $commonAi,
            ],
        ];
    }
}
