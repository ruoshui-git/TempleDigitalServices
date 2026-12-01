import { deskActionKey, DeskRequestError, deskRequest } from '@/lib/desk';

export type {
    DocumentSlot,
    GuidedDocumentRef,
    GuidedInfo,
    GuidedScreen,
    RegistrationAction,
    RegistrationDraft,
    RegistrationFields,
    RegistrationSummary,
    StartRegistration,
    ResumeRegistration,
    PrepareDocument,
} from '../../../../../docs/project/contracts/contracts';

type PostOptions = { data: unknown; signal?: AbortSignal };

export async function postGuided(
    path: string,
    options: PostOptions,
    idempotent = false,
) {
    const key = idempotent ? deskActionKey() : undefined;
    for (let attempt = 0; ; attempt++) {
        try {
            return await deskRequest(path, { ...options, method: 'POST', key });
        } catch (error) {
            if (
                !(error instanceof DeskRequestError) ||
                error.detail?.code !== 'E-IDEMP-PENDING' ||
                attempt === 10
            )
                throw error;
            await new Promise((resolve) =>
                setTimeout(resolve, error.retryAfter * 1000),
            );
            options.signal?.throwIfAborted();
        }
    }
}
