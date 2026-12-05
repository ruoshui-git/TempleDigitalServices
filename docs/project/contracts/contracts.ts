export type Id = string;
export type Timestamp = string;
export type DateOnly = string;
export type Sha256 = string;
export type Locale = "zh-CN" | "en";
export type Text = { zh: string; en: string };
export type Intent<Key extends string> = { key: Key; zh: string; en: string };
export type Revision = number;
export type Expected = { expected_revision: Revision };
export type Reason = { reason: string };
export type Intervention = { reason: string | null };
export type Page<T> = { items: T[]; page: number; per_page: number; total: number };

export type CheckStatus =
  | "draft"
  | "submitted"
  | "on_hold"
  | "correction_required"
  | "replacement_required"
  | "accepted"
  | "returned"
  | "cancelled";
export type Custody = "not_received" | "received" | "returned_to_member";
export type Verification = "unverified" | "verified" | "discrepancy";
export type VersionStatus = "pending" | "current" | "superseded";
export type BatchStatus = "open" | "prepared" | "submitted";
export type Side = "front" | "back";
export type CheckSlot = Side | "signature" | "acknowledgment";
export type CheckFields = {
  member_name: string;
  payer_name: string | null;
  contact: string | null;
  check_number: string;
  check_date: DateOnly;
  amount_cents: number;
  purpose_category_id: Id | null;
  custom_purpose: string | null;
  notes: string | null;
  staff_notes: string | null;
};
export type VersionData = { [K in keyof CheckFields]: CheckFields[K] | null };
export type MemberFields = Omit<
  CheckFields,
  "amount_cents" | "purpose_category_id" | "custom_purpose" | "staff_notes"
> & {
  amount: string;
  purpose_category_id: Id;
};
export type MemberEdit = Expected & Partial<MemberFields>;
export type SideRequirements = { front: boolean; back: boolean };
export type Photo = {
  side: Side;
  sha256: Sha256;
  mime: "image/jpeg";
  width: number;
  height: number;
  bytes: number;
};
export type PhotoSlots = { [S in Side]: Omit<Photo, "side"> | null };
export type SideHashes = { [S in Side]: Sha256 | null };
export type Purpose = {
  public_id: Id;
  name_zh: string;
  name_en: string;
  active: boolean;
  sort: number;
};
export type PurposeInput = Omit<Purpose, "public_id">;
export type Location = {
  public_id: Id;
  name: string;
  slug: string;
  active: boolean;
  required: SideRequirements;
};
export type LocationInput = Omit<Location, "public_id" | "slug">;
export type MemberLanding = { slug: string; location_name: string };
export type MemberDraft = {
  public_id: Id;
  check_version: number;
  revision: Revision;
  locale: Locale;
  values: { [K in keyof MemberFields]: MemberFields[K] | null };
  /** Read-only custom purpose on the granted pending version. */
  staged_custom_purpose: string | null;
  purposes: Purpose[];
  required: SideRequirements;
  photos: PhotoSlots;
};
export type Receipt = { reference: Id; instructions: string };
export type Fix =
  | { kind: "correction"; draft_url: string }
  | { kind: "replacement"; start_url: string }
  /** The URL renders MemberDraft for the live successor in the same replacement lineage. */
  | { kind: "replacement_resume"; draft_url: string };
export type Redeem = { token: string };
export type ImageUpload = Expected & { image: File };
export type StaffImageUpload = ImageUpload & Intervention;
export type ImageResult = { check_version: number; revision: Revision; photo: Photo };
export type MemberIntent = Intent<"cc.member.acknowledge">;
export type StaffIntent = Intent<"cc.staff.attest">;
export type SignedDisplay = {
  check_public_id: Id;
  check_version: number;
  member_name: string;
  payer_name: string | null;
  check_number: string;
  check_date: DateOnly;
  amount_cents: number;
  amount_display: string;
  purpose_category_id: Id | null;
  purpose_label_zh: string;
  purpose_label_en: string;
  custom_purpose: string | null;
  images: SideHashes;
};
export type MemberAck = SignedDisplay & { kind: "member_ack"; intent: MemberIntent };
export type StaffAttestation = SignedDisplay & {
  kind: "staff_attestation";
  staff_public_id: Id;
  intent: StaffIntent;
};
export type Acknowledgment = MemberAck | StaffAttestation;
export type Review = { payload: MemberAck; review_digest: Sha256 };
export type MemberSubmit = Expected & {
  review_digest: Sha256;
  signature_png: string;
  intent: true;
};
export type EvidenceSummary = { public_id: Id; signed_at: Timestamp; review_digest: Sha256 } & (
  | { type: "member_ack"; payload: MemberAck; signature_sha256: Sha256 }
  | { type: "staff_attestation"; payload: StaffAttestation; signature_sha256: null }
);
export type PurposeChoice =
  | { kind: "category"; purpose_category_id: Id }
  | { kind: "custom"; label: string };
export type VerificationInput =
  | { verification: "verified"; note: null }
  | { verification: "discrepancy"; note: string };
export type CustodyInput = Expected & { action: "receive" };
export type StaffCheckAction =
  | { action: "hold" | "require_replacement" | "return" | "cancel"; reason: string }
  | { action: "require_correction"; reason: string; fields: MaterialField[] }
  | { action: "accept" };
export type MaterialField =
  | "member_name"
  | "payer_name"
  | "check_number"
  | "check_date"
  | "amount"
  | "purpose"
  | Side;
export type StaffCheckValues = Omit<MemberFields, "purpose_category_id"> & {
  purpose: PurposeChoice;
  staff_notes: string | null;
};
export type QuickEntry = {
  location_public_id: Id;
  values: StaffCheckValues;
  custody: "not_received" | "received";
  verification: VerificationInput | { verification: "unverified"; note: null };
  accept: boolean;
  replaces_check_id: Id | null;
  override: { warning: "possible_duplicate"; reason: string } | null;
  attestation: { intent: true };
};
export type QuickEntryForm = QuickEntry & { front?: File; back?: File };
export type EditCheckPurpose = Expected & Intervention & { purpose: PurposeChoice };
export type EditNotes = Expected & {
  contact: string | null;
  notes: string | null;
  staff_notes: string | null;
};
export type StageChanges = {
  member_name?: string;
  payer_name?: string | null;
  check_number?: string;
  check_date?: DateOnly;
  amount?: string;
  purpose?: PurposeChoice;
};
export type VersionWrite = Expected &
  (
    | { action: "stage"; changes: StageChanges }
    | { action: "promote"; attestation: { intent: true } }
  );
export type IssueGrant = Expected & Reason & { kind: "correction" | "replacement" };
export type GrantLink = { url: string; expires_at: Timestamp; revision: Revision };
export type CheckRow = {
  public_id: Id;
  revision: Revision;
  source: "member" | "staff";
  location_public_id: Id;
  status: CheckStatus;
  custody: Custody;
  verification: Verification;
  member_name: string | null;
  payer_name: string | null;
  check_number: string | null;
  check_date: DateOnly | null;
  amount_cents: number | null;
  purpose: Text | null;
  batch_public_id: Id | null;
  possible_duplicate_of_id: Id | null;
  duplicate_dismissed: boolean;
};
export type CheckVersion = {
  version: number;
  status: VersionStatus;
  values: VersionData;
  photos: PhotoSlots;
  evidence: EvidenceSummary | null;
  created_at: Timestamp;
};
export type AuditChanges = Partial<{
  state: string;
  status: string;
  custody: Custody;
  verification: Verification;
  revision: number;
  version: number;
  report_revision: number;
  generation: number;
  paused: boolean;
  front_required: boolean;
  back_required: boolean;
}>;
export type AuditEvent = {
  actor_type: "staff" | "member" | "kiosk" | "system";
  actor_public_id: Id | null;
  action: string;
  subject_type: string;
  subject_public_id: Id;
  changes: AuditChanges;
  reason_code: string | null;
  request_id: Id;
  created_at: Timestamp;
};
export type AuditPage = Page<AuditEvent>;
export type CheckHistory = AuditEvent & {
  seq: number;
  reason: string | null;
  affected_fields: MaterialField[] | null;
};
export type CheckDetail = CheckRow & {
  verification_note: string | null;
  replaces_check_id: Id | null;
  required: SideRequirements;
  submitted_at: Timestamp | null;
  accepted_at: Timestamp | null;
  accepted_by: Id | null;
  versions: CheckVersion[];
  history: Page<CheckHistory>;
  actions: Array<
    | StaffCheckAction["action"]
    | "receive"
    | "verify"
    | "edit_notes"
    | "edit_purpose"
    | "upload_photo"
    | "stage"
    | "promote"
    | "issue_grant"
    | "dismiss_duplicate"
    | "assign_batch"
  >;
};
export type BatchOption = Pick<
  BatchDetail,
  "public_id" | "title" | "code" | "status" | "revision" | "location_public_id"
>;
export type CheckList = Page<CheckRow> & {
  batches: BatchOption[];
  counters: Record<
    | "awaiting_physical"
    | "awaiting_verification"
    | "discrepancies"
    | "possible_duplicates"
    | "staff_created",
    number
  >;
};

export type PurposeSnapshot = {
  purpose_category_id: Id | null;
  purpose_label_zh: string;
  purpose_label_en: string;
  custom_purpose: string | null;
};
export type AmendmentDelta = { check_public_id: Id } & (
  | { field: "amount_cents"; before: number; after: number }
  | { field: "purpose"; before: PurposeSnapshot; after: PurposeSnapshot }
  | { field: "notes"; before: string | null; after: string | null }
);
export type AmendedPurpose = Omit<Extract<AmendmentDelta, { field: "purpose" }>, "after"> & {
  after: PurposeChoice;
};
export type AmendmentPublish = Reason & {
  expected_base_revision: Revision;
  deltas: Array<Exclude<AmendmentDelta, { field: "purpose" }> | AmendedPurpose>;
};
export type ManifestAmendment = AmendmentDelta & {
  reason: string;
  staff_public_id: Id;
  amended_at: Timestamp;
};
export type ManifestRow = PurposeSnapshot & {
  seq: number;
  check_public_id: Id;
  check_version: number;
  member_name: string;
  payer_name: string | null;
  check_number: string;
  check_date: DateOnly;
  amount_cents: number;
  notes: string | null;
  evidence: EvidenceSummary;
  images: SideHashes;
  acknowledgment_sha256: Sha256;
  divergence: { amount: boolean; purpose: boolean };
};
export type Totals = {
  count: number;
  amount_cents: number;
  date_from: DateOnly | null;
  date_to: DateOnly | null;
};
export type BatchInput = {
  title: string;
  report_heading: string;
  notes: string | null;
  location_public_id: Id;
};
export type Manifest = {
  schema_version: 1;
  batch: Omit<BatchInput, "location_public_id"> & {
    public_id: Id;
    code: string;
    location: { public_id: Id; name: string };
    report_revision: Revision;
    kind: "original" | "amended";
    base_report_revision: Revision | null;
    generated_at: Timestamp;
  };
  rows: ManifestRow[];
  totals: Totals;
  amendments: ManifestAmendment[];
};
export type AddCheck = Expected & { check_public_id: Id; expected_check_revision: Revision };
export type RemoveCheck = Expected & { expected_check_revision: Revision };
export type MoveCheck = RemoveCheck & {
  destination_public_id: Id;
  expected_destination_revision: Revision;
};
export type HandoverInput = { selected_revision: Revision; confirmation: true };
export type InitialSubmit = Expected & HandoverInput;
export type Handover = {
  report_revision: Revision;
  submitted_at: Timestamp;
  submitted_by: Id;
  confirmation: Text;
};
export type ReportSummary = {
  report_revision: Revision;
  kind: "original" | "amended";
  generated_at: Timestamp;
  manifest_sha256: Sha256;
  pdf_sha256: Sha256;
  invalidated_at: Timestamp | null;
  handover: Handover | null;
};
export type BatchRow = BatchInput & {
  public_id: Id;
  code: string;
  status: BatchStatus;
  revision: Revision;
  totals: Totals;
  submitted_at: Timestamp | null;
  effective_revision: Revision | null;
};
export type BatchDetail = BatchRow & {
  checks: CheckRow[];
  reports: ReportSummary[];
  actions: Array<
    "edit" | "add" | "remove" | "move" | "prepare" | "reopen" | "submit" | "amend" | "handover"
  >;
};
/** v1.2 (D-016): batch.prepare result. `prepared_report` is the report revision allocated by THIS preparation; an idempotent replay returns the same revision (with `invalidated_at` set if the batch was reopened since), never a later re-preparation. `batch` is the current detail. */
export type BatchPrepared = {
  batch: BatchDetail;
  prepared_report: ReportSummary;
};
export type ReportView = {
  manifest: Manifest;
  report: ReportSummary;
  revisions: ReportSummary[];
  effective_revision: Revision;
};
export type AmendmentConflict = {
  batch_public_id: Id;
  latest_published_revision: Revision;
  manifest_sha256: Sha256;
};
export type BatchRevisionConflict = {
  batch: BatchDetail;
  check: CheckDetail | null;
  destination: BatchDetail | null;
};

export type RegistrationState =
  | "collecting"
  | "under_review"
  | "correction_requested"
  | "awaiting_confirmation"
  | "confirmed"
  | "agreement_prepared"
  | "document_review"
  | "awaiting_signature"
  | "signed"
  | "completed"
  | "cancelled";
export type RegistrationFields = {
  name: string;
  phone: string;
  email: string | null;
  address: string | null;
  preferred_language: Locale;
  emergency_contact: { name: string; phone: string } | null;
  consent_registration: boolean;
  consent_contact: boolean;
};
export type RegistrationDraft = {
  [K in keyof RegistrationFields]: K extends "emergency_contact"
    ? PresetInfo | null
    : RegistrationFields[K] | null;
};
export type PresetInfo = { name: string | null; phone: string | null };
export type AgreementVariables = RegistrationFields & {
  registration_public_id: Id;
  submission_version: number;
  prepared_at: Timestamp;
};
export type DocumentSlot = "reviewed_pdf" | "signed_pdf" | "certificate" | "signature";
export type KioskDocumentSlot = "reviewed_pdf" | "image";
export type DocumentRef = { document_public_id: Id; sha256: Sha256 };
export type GuidedDocumentRef = DocumentRef & { mime: "application/pdf"; pages: number };
export type ManualAssetRef = DocumentRef &
  ({ mime: "application/pdf"; pages: number } | { mime: "image/jpeg" | "image/png"; pages: null });
export type SignatureIntent = Intent<"sd.registration.sign">;
export type Certificate = DocumentRef & {
  schema_version: 1;
  document_version: number;
  submission_version: number;
  registration_public_id: Id;
  signature_sha256: Sha256;
  signed_at: Timestamp;
  workstation_public_id: Id;
  session_public_id: Id;
  generation: number;
  intent: SignatureIntent;
  ua_sha256: Sha256;
};
export type DocumentSummary = GuidedDocumentRef & {
  version: number;
  submission_version: number;
  prepared_at: Timestamp;
  status: "prepared" | "superseded" | "signed" | "signed_superseded";
  signed_sha256: Sha256 | null;
  signed_at: Timestamp | null;
  slots: DocumentSlot[];
};
export type ExternalApp = {
  key: string;
  names: Text;
  mode: "iframe"; // v1.5 (D-026): top_level retired; DB CHECK keeps it for old rows only
  status: "active" | "blocked";
  note: string | null;
  view_only: boolean;
};
// v1.8 (D-030): origin is derived from url; when sent it must match the derived origin.
export type ExternalAppCreate = Omit<ExternalApp, "view_only"> & { url: string; origin?: string };
export type ExternalAppEdit = Partial<Omit<ExternalAppCreate, "key">>;
export type ExternalAvailability = "ready" | "off" | "no_link" | "not_allowed";
export type ExternalAppSetting = ExternalApp & {
  url: string | null;
  origin: string | null;
  availability: ExternalAvailability;
};
export type ExternalPhase = "ready" | "return_pending";
export type ExternalLaunch =
  | { result: "launch"; url: string; mode: ExternalApp["mode"]; state: KioskActive }
  | { result: "return_pending"; state: KioskActive };

type ScreenBase<K extends string, O extends "guided" | "manual", P> = {
  screen_id: Id;
  type: K;
  origin: O;
  payload: P;
  presented_at: Timestamp;
};
type DocumentGrant<T extends DocumentRef> = { document: T; documents: [Id] };
export type WelcomeScreen = ScreenBase<"welcome", "manual", Record<string, never>>;
export type ExternalScreen = ScreenBase<
  "external_app",
  "manual",
  {
    app_key: string;
    names: Text;
    mode: ExternalApp["mode"];
    phase: ExternalPhase;
    banner: Text | null;
    return_requested: boolean;
  }
>;
export type ManualScreen =
  | WelcomeScreen
  | ScreenBase<"waiting", "manual", { message: Text | null }>
  | ScreenBase<"text", "manual", { heading: Text; body: Text }>
  | ScreenBase<"document", "manual", DocumentGrant<ManualAssetRef> & { title: Text }>
  | ScreenBase<"info_request", "manual", { heading: Text; prefill: PresetInfo }>
  | ScreenBase<"confirmation", "manual", { heading: Text; body: Text }>
  | ExternalScreen
  | ScreenBase<"completion", "manual", { heading: Text; body: Text }>;
export type GuidedInfo = ScreenBase<
  "info_request",
  "guided",
  {
    registration_public_id: Id;
    prefill: RegistrationDraft;
    correction_note: string | null;
  }
>;
export type GuidedConfirmation = ScreenBase<
  "confirmation",
  "guided",
  {
    registration_public_id: Id;
    submission_version: number;
    values: RegistrationFields;
  }
>;
export type GuidedDocument = ScreenBase<"document", "guided", DocumentGrant<GuidedDocumentRef>>;
export type GuidedSignature = ScreenBase<
  "signature",
  "guided",
  DocumentGrant<GuidedDocumentRef> & { intent: SignatureIntent }
>;
export type GuidedScreen =
  | GuidedInfo
  | GuidedConfirmation
  | GuidedDocument
  | GuidedSignature
  | ScreenBase<"waiting", "guided", { message_key: "sd.registration.wait_for_staff" }>
  | ScreenBase<
      "completion",
      "guided",
      { message_key: "sd.registration.signed" | "sd.registration.completed" }
    >;
export type Screen = ManualScreen | GuidedScreen;
export type PausedPresentation =
  | Pick<GuidedInfo, "type" | "payload">
  | Pick<GuidedConfirmation, "type" | "payload">
  | Pick<GuidedDocument, "type" | "payload">
  | Pick<GuidedSignature, "type" | "payload">;
export type Present = Expected &
  Intervention &
  (
    | { type: "welcome"; payload: Record<string, never> }
    | { type: "waiting"; payload: Extract<ManualScreen, { type: "waiting" }>["payload"] }
    | { type: "text"; payload: Extract<ManualScreen, { type: "text" }>["payload"] }
    | { type: "document"; payload: { document_public_id: Id; title: Text } }
    | { type: "info_request"; payload: Extract<ManualScreen, { type: "info_request" }>["payload"] }
    | { type: "confirmation"; payload: Extract<ManualScreen, { type: "confirmation" }>["payload"] }
    | { type: "external_app"; payload: { app_key: string } }
    | { type: "completion"; payload: Extract<ManualScreen, { type: "completion" }>["payload"] }
  );
export type Idle = { generation: number; screen: WelcomeScreen };
export type KioskActive = {
  generation: number;
  revision: Revision;
  screen: Screen;
  draft_seq: number;
  /** v1.1 (D-015): true once the current screen has an accepted response; the kiosk then shows a read-only waiting state instead of the form. */
  answered: boolean;
};
export type KioskState = Idle | KioskActive;
export type KioskInput = Expected &
  (
    | {
        origin: "manual";
        type: "info_request";
        action: "submit_info";
        values: { name: string; phone: string };
      }
    | {
        origin: "guided";
        type: "info_request";
        action: "submit_registration";
        values: RegistrationFields;
      }
    | {
        origin: "guided" | "manual";
        type: "confirmation";
        action: "confirm" | "request_correction";
      }
    | ({
        origin: "guided";
        type: "document";
        action: "acknowledge_review";
        last_page: number;
      } & DocumentRef)
    | ({
        origin: "guided";
        type: "signature";
        action: "sign";
        intent: true;
        signature_png: string;
      } & DocumentRef)
  );
export type RecordedResponse =
  | Exclude<KioskInput, { action: "sign" }>
  | (Omit<Extract<KioskInput, { action: "sign" }>, "signature_png" | "intent"> & {
      signature_sha256: Sha256;
      intent: SignatureIntent;
      signed_at: Timestamp;
    });
export type SessionResponse = { screen_id: Id; value: RecordedResponse };
export type DraftValue =
  | { type: "info_request"; origin: "guided"; values: RegistrationDraft }
  | { type: "info_request"; origin: "manual"; values: PresetInfo };
export type DraftWrite = { seq: number } & DraftValue;
export type DraftResult = { draft_seq: number };
export type DraftSnapshot = { screen_id: Id; draft_seq: number; draft: DraftValue | null };
export type RegistrationSummary = {
  public_id: Id;
  state: RegistrationState;
  revision: Revision;
  paused: boolean;
  previous_registration_id: Id | null;
  submission_version: number | null;
  submission: RegistrationFields | null;
  review_note: string | null;
  document: DocumentSummary | null;
};
export type Workstation = {
  public_id: Id;
  name: string;
  generation: number;
  last_seen_at: Timestamp | null;
  presence: "online" | "stale" | "offline";
  paired: boolean;
  /** v1.7 (D-029): null unless paired, online or stale, and reported within 60 s. */
  battery: { level: number; charging: boolean } | null;
  active_session: { public_id: Id | null; revision: Revision | null; own: boolean } | null;
};
export type SessionSummary = {
  public_id: Id;
  workstation_public_id: Id;
  employee_public_id: Id;
  generation: number;
  status: "active" | "ended";
  revision: Revision;
  started_at: Timestamp;
  ended_at: Timestamp | null;
  end_reason: string | null;
};
export type SessionState = {
  kiosk: KioskActive;
  session: SessionSummary;
  registration: RegistrationSummary | null;
  draft: DraftSnapshot;
  response: SessionResponse | null;
  event_seq: number;
};
export type SessionEvent = {
  seq: number;
  actor: { type: "staff" | "kiosk" | "system"; public_id: Id | null };
  created_at: Timestamp;
} & (
  | {
      type: "session.started";
      data: { generation: number; reason_code: string | null };
    }
  | {
      type: "session.ended" | "session.takeover" | "workstation.reset";
      data: { generation: number; reason_code: string | null; reason?: string | null };
    }
  | {
      type: "screen.presented";
      data: { screen_id: Id; type: Screen["type"]; origin: Screen["origin"] };
    }
  | {
      type: "registration.transition";
      data: {
        registration_public_id: Id;
        state: RegistrationState;
        revision: Revision;
        paused: boolean;
      };
    }
  | { type: "kiosk.response"; data: { screen_id: Id; action: KioskInput["action"] } }
  | {
      type: "external.launched" | "external.return_requested" | "external.completed";
      data: { screen_id: Id; app_key: string };
    }
);
export type SessionHistoryPage = Page<SessionSummary> & {
  workstations: Pick<Workstation, "public_id" | "name">[];
};
export type SessionPage = {
  state: SessionState;
  timeline: Page<SessionEvent>;
  documents: DocumentSummary[];
};
export type ConsolePage = {
  workstations: Workstation[];
  selected_workstation_id: Id | null;
  manual_assets: ManualAssetRef[];
};
// v1.6 (D-027): console "Add a device" page.
export type DeviceSetupPage = {
  kiosk_url: string;
  setup_url: string | null;
  ca_sha256: string | null; // 64 uppercase hex digits
};
export type ViewScreen =
  | { mode: "kiosk"; screen: Screen }
  | {
      mode: "mirror";
      screen: Screen;
      draft: DraftValue | null;
      response: RecordedResponse | null;
    };
export type PairRequest = { code: string };
export type Pairing = { code: string; expires_at: Timestamp };
export type WorkstationCreate = { name: string };
export type StartSession = { expected_generation: number };
export type ResetWorkstation = StartSession & Intervention & { expected_revision: Revision | null };
export type Takeover = StartSession & Expected & Reason;
export type EndSession = Expected & Intervention;
export type StartRegistration = Expected & Intervention & { previous_registration_id: Id | null };
export type RegistrationAction = Expected &
  Intervention & { expected_registration_revision: Revision } & (
    | { action: "request_correction" | "add_correction_note"; note: string }
    | { action: "approve" | "present_document" | "complete" }
    | { action: "correct_signed"; note: string }
    | { action: "cancel"; cancel_reason: string }
  );
export type ResumeRegistration = Expected &
  Intervention & { expected_registration_revision: Revision };
export type PrepareDocument = ResumeRegistration & { submission_version: number };
export type CompleteExternal = Expected & Intervention & { screen_id: Id };
export type ExternalWrite = Expected;
export type WorkstationResult = { workstation: Workstation; kiosk: Idle };
export type WorkstationConflict = { workstation: Workstation; state: SessionState | null };
