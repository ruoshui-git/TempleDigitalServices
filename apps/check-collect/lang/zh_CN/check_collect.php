<?php

return [
    'invalid' => ':attribute 字段无效。',
    'receipt' => '已提交，请将支票原件投入收集箱。收集员核对后才算完成登记。',
    'intents' => [
        'member' => '我已核对上述支票登记信息及照片，并确认提交。',
        'staff' => '我确认已按所示信息登记此支票。',
        'handover' => '我已将支票原件及签名报表移交总秘书处',
    ],
    'errors' => [
        'E-AUTH' => '请登录后继续。',
        'E-SCOPE' => '此记录或文件不可用。',
        'E-CAPABILITY' => '您的角色没有执行此操作的权限。',
        'E-STALE-REVISION' => '此记录已更新，请查看最新版本。',
        'E-TRANSITION' => '当前状态无法执行此操作。',
        'E-REVIEW-STALE' => '请重新核对当前支票登记信息及照片。',
        'E-IMG-SIZE' => '照片超过上传大小限制。',
        'E-IMG-FORMAT' => '请使用可读取的 JPEG、PNG 或 WebP 照片。',
        'E-IMG-RESOLUTION' => '照片分辨率不符合要求。',
        'E-IMG-LIMIT' => '此版本的该照片位置已达到上传次数限制。',
        'E-ATTACHMENT-REQUIRED' => '请先上传所需的支票照片。',
        'E-SIGNATURE' => '请重新签名。',
        'E-DUPLICATE' => '请先处理可能重复的支票。',
        'E-SUCCESSOR' => '请核对原支票及补交支票的当前状态。',
        'E-BATCH-FROZEN' => '此批次已锁定。若仍处于已生成报表状态，可重新打开。',
        'E-REPORT-REVISION' => '请核对并选择有效的报表版本。',
    ],
];
