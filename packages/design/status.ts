export const statusTone = {
    neutral: 'bg-muted text-muted-foreground',
    success: 'bg-tds-success-tint text-tds-success',
    warning: 'bg-tds-warning-tint text-tds-warning',
    error: 'bg-tds-error-tint text-tds-error',
    info: 'bg-tds-info-tint text-tds-info',
} as const;

type Tone = keyof typeof statusTone;

function status(tone: Tone, zh: string, en: string) {
    return { tone, label: { 'zh-CN': zh, en } };
}

export const statusMeta = {
    'check.draft': status('neutral', '草稿', 'Draft'),
    'check.submitted': status('info', '待审核', 'Submitted'),
    'check.on_hold': status('warning', '暂缓处理', 'On hold'),
    'check.correction_required': status(
        'error',
        '待修改',
        'Correction required',
    ),
    'check.replacement_required': status(
        'error',
        '待更换支票',
        'Replacement required',
    ),
    'check.accepted': status('success', '已审核通过', 'Accepted'),
    'check.returned': status('error', '已退回', 'Returned'),
    'check.cancelled': status('neutral', '作废', 'Cancelled'),
    'batch.open': status('info', '收集中', 'Open'),
    'batch.prepared': status('warning', '待移交', 'Prepared for handover'),
    'batch.submitted': status('success', '已移交总秘书处', 'Submitted'),
    'physical.not_received': status('warning', '未收到', 'Not received'),
    'physical.received': status('success', '已收到', 'Received'),
    'physical.returned_to_member': status(
        'neutral',
        '已退还',
        'Returned to member',
    ),
    online: status('success', '在线', 'Online'),
    offline: status('error', '离线', 'Offline'),
    in_progress: status('info', '进行中', 'In progress'),
    external_form: status('info', '外部表单', 'External form'),
} as const;

export type Status = keyof typeof statusMeta;
