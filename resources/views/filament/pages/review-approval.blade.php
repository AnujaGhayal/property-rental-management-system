<x-filament-panels::page>
    @php
        $signing = $approval->type === \App\Enums\ApprovalType::AgreementSigning;
        $agreementFullySigned = $signing
            && $approval->subject instanceof \App\Models\Agreement
            && $approval->subject->tenant_signed_at
            && $approval->subject->landlord_signed_at;
    @endphp

    <x-filament::section :heading="$agreementFullySigned ? 'Agreement fully signed' : ($approval->type->getLabel().' - request #'.$approval->id)">
        <div class="approval-overview">
            <div class="approval-status-row">
                <span class="approval-status-pill approval-status-{{ $approval->status->value }}">{{ $agreementFullySigned ? 'Fully signed' : $approval->status->getLabel() }}</span>
                @if($approval->status === \App\Enums\ApprovalStatus::Pending)
                    <span class="approval-expiry">Expires {{ $approval->expires_at->format('d M Y, H:i') }}</span>
                @endif
                @if($approval->requester)<span class="approval-requester">Requested by <strong>{{ $approval->requester->name }}</strong></span>@endif
            </div>

            @if($approval->request_message && ! $agreementFullySigned)
                <div class="approval-request-message">{{ $approval->request_message }}</div>
            @endif

            <dl class="approval-details-grid">
                @foreach($lines as $label => $value)
                    @if($value !== null)
                        <div class="approval-detail">
                            <dt>{{ $label }}</dt>
                            <dd>{{ $value }}</dd>
                        </div>
                    @endif
                @endforeach
            </dl>

            @if($signing && $approval->subject)
                <a class="approval-agreement-link" href="{{ route('agreements.print', $approval->subject) }}" target="_blank" rel="noopener">
                    <span class="approval-agreement-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-document-text" /></span>
                    <span class="approval-agreement-copy"><strong>{{ $agreementFullySigned ? 'View the signed agreement' : 'Review the full agreement' }}</strong><small>{{ $agreementFullySigned ? 'Open the completed agreement in a new tab.' : 'Open the complete agreement in a new tab before signing.' }}</small></span>
                    <x-filament::icon class="approval-agreement-arrow" icon="heroicon-o-arrow-top-right-on-square" />
                </a>
            @endif
        </div>
    </x-filament::section>

    @if($approval->approver?->isStaff() && (($approval->subject instanceof \App\Models\PropertySubmission && $approval->subject->attachments()->where('collection', 'title_deed')->exists()) || ($approval->type === \App\Enums\ApprovalType::PropertyVerification && $approval->subject instanceof \App\Models\Property && ($approval->subject->attachments()->where('collection', 'title_deed')->exists() || $approval->subject->ownerships()->whereHas('attachments', fn ($q) => $q->where('collection', 'deed'))->exists()))))
        <x-filament::section heading="Ownership document">
            @php
                $deeds = $approval->subject instanceof \App\Models\PropertySubmission
                    ? $approval->subject->attachments()->where('collection', 'title_deed')->get()
                    : $approval->subject->attachments()->where('collection', 'title_deed')->get()->merge(
                        $approval->subject->ownerships()->with('attachments')->get()->flatMap(fn ($ownership) => $ownership->attachments->where('collection', 'deed'))
                    );
            @endphp
            @if($deeds->isEmpty())
                <p class="text-sm text-danger-600">No title deed has been submitted.</p>
            @else
                <div class="ownership-document-list">
                    <p class="ownership-document-intro">The landlord submitted this title deed for administrator review. Open and check the document before making your decision.</p>
                    <ul class="ownership-documents">
                    @foreach($deeds as $deed)
                        @php
                            $deedExtension = strtoupper(pathinfo($deed->original_name, PATHINFO_EXTENSION) ?: 'FILE');
                            $deedSize = $deed->size >= 1048576
                                ? number_format($deed->size / 1048576, 1).' MB'
                                : number_format($deed->size / 1024, 0).' KB';
                            $uploaderName = $deed->uploader?->name;
                        @endphp
                        <li class="ownership-document-card">
                            <div class="ownership-document-file">
                                <span class="ownership-document-icon" aria-hidden="true">
                                    <x-filament::icon icon="heroicon-o-document-text" />
                                </span>
                                <div class="ownership-document-info">
                                    <p class="ownership-document-name" title="{{ $deed->original_name }}">{{ $deed->original_name }}</p>
                                    <p class="ownership-document-meta">{{ $deedExtension }} <span aria-hidden="true">·</span> {{ $deedSize }}{{ $uploaderName ? ' · Uploaded by '.$uploaderName : '' }}</p>
                                </div>
                            </div>
                            <a class="ownership-document-open" href="{{ route('attachments.show', $deed) }}" target="_blank" rel="noopener">
                                <x-filament::icon icon="heroicon-o-arrow-top-right-on-square" />
                                Open document
                            </a>
                        </li>
                    @endforeach
                    </ul>
                </div>
            @endif
        </x-filament::section>
    @endif

    @if($approval->decision)
        <x-filament::section heading="Decision">
            <p class="text-sm">
                {{ str_replace('_', ' ', $approval->decision) }} by {{ $approval->decider?->name }} on {{ $approval->decided_at?->format('d M Y H:i') }}
                @if($approval->comment)<br><em>“{{ $approval->comment }}”</em>@endif
                @if($approval->intervention_reason)<br><strong>Intervention reason:</strong> {{ $approval->intervention_reason }}@endif
            </p>
        </x-filament::section>
    @endif

    @if($pending && ($isApprover || $canIntervene))
        <x-filament::section heading="Your decision">
            @if($isApprover && $otpRequired)
                <form method="POST" action="{{ route('approvals.code', $approval) }}" class="mb-4">@csrf
                    <p class="mb-2 text-sm">For security, confirm your decision with a one-time code.</p>
                    <x-filament::button type="submit" color="gray">Send me a code</x-filament::button>
                </form>
            @endif

            <form method="POST" action="{{ route('approvals.decide', $approval) }}" enctype="multipart/form-data" class="space-y-4">@csrf
                @error('decision')<p class="text-sm text-danger-600">{{ $message }}</p>@enderror

                @if(!empty($landlords))
                    <div>
                        <label for="ll" class="mb-1 block text-sm font-medium">Assign the landlord account that owns this property <span class="text-gray-500">(required to accept)</span></label>
                        <select id="ll" name="landlord_id" class="w-full rounded-lg border-gray-300 dark:border-white/10 dark:bg-gray-900">
                            <option value="">Choose…</option>
                            @foreach($landlords as $id => $name)<option value="{{ $id }}" @selected(old('landlord_id') == $id)>{{ $name }}</option>@endforeach
                        </select>
                        @error('landlord_id')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                    </div>
                @endif

                @if($approval->subject instanceof \App\Models\PropertySubmission && $isApprover && auth()->id() === $approval->subject->landlord_id && ! $approval->subject->attachments()->where('collection', 'title_deed')->exists())
                    <div class="deed-upload-panel">
                        <div class="deed-upload-heading">
                            <div class="deed-upload-icon"><x-filament::icon icon="heroicon-o-cloud-arrow-up" style="width:22px;height:22px" /></div>
                            <div>
                                <div class="deed-upload-title">Upload title deed <span class="deed-required">Required to accept</span></div>
                                <p class="deed-upload-subtitle">An administrator will review it before the property is accepted. You can decline without uploading a document.</p>
                            </div>
                        </div>

                        <input id="title_deed_document" name="title_deed_document" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" aria-describedby="title-deed-help" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">
                        <label id="title-deed-dropzone" for="title_deed_document" class="deed-dropzone">
                            <x-filament::icon icon="heroicon-o-cloud-arrow-up" style="width:30px;height:30px;color:#8b929c" />
                            <span id="title-deed-prompt" class="deed-dropzone-prompt">Choose a file or drag and drop it here</span>
                            <span id="title-deed-help" class="deed-dropzone-help">PDF, JPG, PNG, or WebP · Maximum size 10 MB</span>
                            <span id="title-deed-browse" class="deed-browse-button">Browse files</span>
                            <span id="title-deed-name" class="deed-selected-file" style="display:none"></span>
                        </label>
                        @error('title_deed_document')<p class="deed-upload-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                @endif

                @if($signing)
                    <div class="agreement-signature-block">
                        <label for="sn" class="agreement-signature-label">Type your full name to sign</label>
                        <p class="agreement-signature-match">Enter the name exactly as shown on your account: <strong>{{ auth()->user()->name }}</strong></p>
                        <input id="sn" name="signature_name" type="text" value="{{ old('signature_name') }}" autocomplete="name" minlength="3" maxlength="160" required placeholder="Enter your full name" class="agreement-signature-input">
                        @error('signature_name')<p class="agreement-signature-error" role="alert">{{ $message }}</p>@enderror
                        <p class="agreement-signature-note">By signing, you confirm that you have read and agree to the agreement. This records your acknowledgement in PRMS; it is not a certified electronic signature.</p>
                    </div>
                @endif

                @if($isApprover && $otpRequired)
                    <div>
                        <label for="code" class="mb-1 block text-sm font-medium">One-time code <span class="text-gray-500">(required)</span></label>
                        <input id="code" name="code" type="text" inputmode="numeric" maxlength="6" autocomplete="one-time-code" class="w-full rounded-lg border-gray-300 dark:border-white/10 dark:bg-gray-900">
                        @error('code')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                        @error('otp')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                    </div>
                @elseif(!$isApprover)
                    <div>
                        <label for="ir" class="mb-1 block text-sm font-medium">Reason for intervening <span class="text-gray-500">(required, audited)</span></label>
                        <input id="ir" name="intervention_reason" type="text" value="{{ old('intervention_reason') }}" class="w-full rounded-lg border-gray-300 dark:border-white/10 dark:bg-gray-900">
                        @error('intervention_reason')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                        <p class="mt-2 text-xs text-gray-500">You are acting on behalf of {{ $approval->approver->name }}. This will be recorded in the audit log.</p>
                    </div>
                @endif

                @error('approval')<p class="text-sm text-danger-600">{{ $message }}</p>@enderror
                <div class="agreement-actions">
                    <x-filament::button type="submit" name="decision" value="rejected" color="danger" onclick="return confirm('{{ $signing ? 'Decline to sign' : 'Decline this request' }}? Your decision will be sent to the requester.')">{{ $signing ? 'Decline to sign' : 'Decline' }}</x-filament::button>
                    <x-filament::button type="submit" name="decision" value="approved" color="success" onclick="return confirm('{{ $signing ? 'Sign this agreement' : 'Accept this request' }}? This cannot be undone.')">{{ $signing ? 'Sign the agreement' : 'Accept' }}</x-filament::button>
                </div>
            </form>
        </x-filament::section>
    @elseif($pending)
        <x-filament::section>
            <p class="text-sm text-gray-500">Only {{ $approval->approver->name }} can decide this request.</p>
        </x-filament::section>
    @endif

    @if(! auth()->user()->isLandlord() && (auth()->user()->isStaff() || auth()->id() === $approval->requested_by))
        <x-filament::section heading="Notifications">
            @if($approval->status === \App\Enums\ApprovalStatus::Pending && auth()->user()->can('resend', $approval))
                <form method="POST" action="{{ route('approvals.resend', $approval) }}" class="mb-3">@csrf
                    <x-filament::button type="submit" color="gray">Resend notification to approver</x-filament::button>
                </form>
            @endif
            <details class="text-sm">
                <summary>Notification delivery ({{ $approval->notifications->count() }})</summary>
                @foreach($approval->notifications as $notification)
                    <div class="py-1">{{ $notification->created_at->format('d M H:i') }} · {{ $notification->channel }} → {{ $notification->destination ?? 'in-app' }} · <strong>{{ $notification->status }}</strong>@if($notification->error) ({{ $notification->error }})@endif</div>
                @endforeach
            </details>
        </x-filament::section>
    @endif
</x-filament-panels::page>

@once
    <style>
        .approval-overview{display:grid;gap:18px}
        .approval-status-row{display:flex;flex-wrap:wrap;align-items:center;gap:9px 14px}
        .approval-status-pill{display:inline-flex;align-items:center;border:1px solid #3f3f46;border-radius:999px;background:#27272a;padding:5px 11px;color:#e4e4e7;font-size:12px;font-weight:650}
        .approval-status-pending{border-color:#854d0e;background:#422006;color:#fde68a}
        .approval-status-approved{border-color:#166534;background:#052e16;color:#86efac}
        .approval-status-rejected,.approval-status-expired{border-color:#7f1d1d;background:#450a0a;color:#fca5a5}
        .approval-expiry,.approval-requester{color:#a1a1aa;font-size:13px}
        .approval-requester strong{color:#e4e4e7;font-weight:650}
        .approval-request-message{border:1px solid #30323a;border-left:3px solid #0f766e;border-radius:10px;background:#202126;padding:13px 15px;color:#e4e4e7;font-size:14px;line-height:1.6;white-space:pre-line}
        .approval-details-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:10px;margin:0}
        .approval-detail{min-width:0;border:1px solid #30323a;border-radius:10px;background:#1b1c20;padding:12px 14px}
        .approval-detail dt{color:#a1a1aa;font-size:12px;font-weight:550}
        .approval-detail dd{margin:5px 0 0;overflow-wrap:anywhere;color:#f4f4f5;font-size:14px;font-weight:600;line-height:1.5}
        .approval-agreement-link{display:flex;align-items:center;gap:12px;max-width:760px;border:1px solid #245e58;border-radius:12px;background:#172322;padding:13px 15px;color:#f4f4f5;text-decoration:none;transition:border-color .15s ease,background .15s ease,transform .15s ease}
        .approval-agreement-link:hover{transform:translateY(-1px);border-color:#14b8a6;background:#1b2a28;color:#fff}
        .approval-agreement-icon{display:flex;flex:0 0 40px;align-items:center;justify-content:center;width:40px;height:40px;border:1px solid #285b55;border-radius:10px;background:#20312f;color:#5eead4}
        .approval-agreement-icon svg,.approval-agreement-arrow{width:19px;height:19px}
        .approval-agreement-copy{display:grid;gap:3px;min-width:0}
        .approval-agreement-copy strong{font-size:14px;font-weight:650}
        .approval-agreement-copy small{color:#a1a1aa;font-size:12px;line-height:1.45}
        .approval-agreement-arrow{flex:0 0 auto;margin-left:auto;color:#5eead4}
        html:not(.dark) .approval-status-pill{border-color:#d1d5db;background:#f3f4f6;color:#374151}
        html:not(.dark) .approval-status-pending{border-color:#fcd34d;background:#fffbeb;color:#92400e}
        html:not(.dark) .approval-status-approved{border-color:#86efac;background:#f0fdf4;color:#166534}
        html:not(.dark) .approval-status-rejected,html:not(.dark) .approval-status-expired{border-color:#fca5a5;background:#fef2f2;color:#991b1b}
        html:not(.dark) .approval-expiry,html:not(.dark) .approval-requester,html:not(.dark) .approval-detail dt{color:#64748b}
        html:not(.dark) .approval-requester strong{color:#1f2937}
        html:not(.dark) .approval-request-message,html:not(.dark) .approval-detail{border-color:#dbe2e8;background:#f8fafc;color:#1f2937}
        html:not(.dark) .approval-detail dd{color:#111827}
        html:not(.dark) .approval-agreement-link{border-color:#99f6e4;background:#f0fdfa;color:#111827}
        html:not(.dark) .approval-agreement-link:hover{border-color:#0f766e;background:#ccfbf1;color:#111827}
        html:not(.dark) .approval-agreement-icon{border-color:#99f6e4;background:#fff;color:#0f766e}
        html:not(.dark) .approval-agreement-copy small{color:#64748b}
        html:not(.dark) .approval-agreement-arrow{color:#0f766e}
        @media(max-width:520px){.approval-agreement-link{align-items:flex-start}.approval-agreement-arrow{margin-top:10px}}
        .ownership-document-list{display:grid;gap:15px}
        .ownership-document-intro{margin:0;color:#a1a1aa;font-size:13px;line-height:1.6}
        .ownership-documents{display:grid;gap:10px;margin:0;padding:0;list-style:none}
        .ownership-document-card{display:flex;align-items:center;justify-content:space-between;gap:16px;min-width:0;border:1px solid #36383f;border-radius:13px;background:#202126;padding:14px 16px;box-shadow:0 2px 8px rgb(0 0 0 / 12%)}
        .ownership-document-file{display:flex;align-items:center;gap:13px;min-width:0}
        .ownership-document-icon{display:flex;flex:0 0 42px;align-items:center;justify-content:center;width:42px;height:42px;border:1px solid #245e58;border-radius:11px;background:#18312e;color:#5eead4}
        .ownership-document-icon svg{width:21px;height:21px}
        .ownership-document-info{min-width:0}
        .ownership-document-name{overflow:hidden;margin:0;color:#f4f4f5;font-size:14px;font-weight:650;text-overflow:ellipsis;white-space:nowrap}
        .ownership-document-meta{display:flex;flex-wrap:wrap;gap:5px 12px;margin:5px 0 0;color:#a1a1aa;font-size:12px;line-height:1.5}
        .ownership-document-meta span+span:before{content:'·';margin-right:12px;color:#71717a}
        .ownership-document-open{display:inline-flex;flex:0 0 auto;align-items:center;justify-content:center;gap:8px;min-height:38px;border:1px solid #0f766e;border-radius:9px;background:#0f766e;padding:8px 13px;color:#fff;font-size:12px;font-weight:650;text-decoration:none;transition:background .15s ease,border-color .15s ease}
        .ownership-document-open:hover{border-color:#0d9488;background:#0d9488;color:#fff}
        .ownership-document-open:focus-visible{outline:3px solid rgb(45 212 191 / 55%);outline-offset:2px}
        .ownership-document-open svg{width:15px;height:15px}
        html:not(.dark) .ownership-document-intro{color:#64748b}
        html:not(.dark) .ownership-document-card{border-color:#dbe2e8;background:#f8fafc;box-shadow:0 2px 7px rgb(15 23 42 / 5%)}
        html:not(.dark) .ownership-document-name{color:#111827}
        html:not(.dark) .ownership-document-meta{color:#64748b}
        html:not(.dark) .ownership-document-icon{border-color:#99f6e4;background:#f0fdfa;color:#0f766e}
        @media(max-width:640px){.ownership-document-card{align-items:stretch;flex-direction:column}.ownership-document-open{width:100%}}
        .deed-upload-panel{border:1px solid #35363b;border-radius:14px;background:#1b1c20;color:#f4f4f5;padding:20px}
        .deed-upload-heading{display:flex;align-items:center;gap:13px;margin-bottom:18px}
        .deed-upload-icon{display:flex;width:46px;height:46px;flex:0 0 46px;align-items:center;justify-content:center;border:1px solid #3b6e69;border-radius:50%;background:#202a2b;color:#5eead4}
        .deed-upload-title{display:flex;flex-wrap:wrap;align-items:center;gap:9px;font-size:15px;font-weight:650;line-height:1.4}
        .deed-required{border-radius:999px;background:#4a2428;color:#fda4af;padding:3px 9px;font-size:11px;font-weight:650}
        .deed-upload-subtitle{margin:3px 0 0;color:#a1a1aa;font-size:13px;line-height:1.5}
        .deed-dropzone{display:flex;min-height:190px;flex-direction:column;align-items:center;justify-content:center;gap:8px;border:2px dashed #52545c;border-radius:12px;background:#17181b;padding:24px;text-align:center;cursor:pointer;transition:border-color .16s ease,background-color .16s ease,box-shadow .16s ease}
        .deed-dropzone:hover,.deed-dropzone:focus-within{border-color:#14b8a6;background:#1b2425;box-shadow:0 0 0 3px rgb(20 184 166 / 12%)}
        .deed-dropzone.is-dragging{border-color:#2dd4bf;background:#172b2b}
        .deed-dropzone-prompt{margin-top:4px;font-size:15px;font-weight:550;line-height:1.5}
        .deed-dropzone-help{color:#a1a1aa;font-size:12px;line-height:1.5}
        .deed-browse-button{margin-top:8px;border:1px solid #555861;border-radius:8px;background:#24252a;padding:9px 15px;color:#f4f4f5;font-size:13px;font-weight:550;transition:background-color .16s ease,border-color .16s ease}
        .deed-dropzone:hover .deed-browse-button{border-color:#14b8a6;background:#202b2b}
        .deed-selected-file{max-width:100%;overflow-wrap:anywhere;color:#5eead4;font-size:13px;font-weight:550}
        .deed-upload-error{margin:9px 0 0;color:#fda4af;font-size:13px;font-weight:550}
        .agreement-signature-block{display:grid;gap:8px;max-width:720px}
        .agreement-signature-label{display:block;color:#f4f4f5;font-size:15px;font-weight:650}
        .agreement-signature-match{margin:0;color:#a1a1aa;font-size:13px;line-height:1.5}
        .agreement-signature-match strong{color:#e4e4e7;font-weight:650}
        .agreement-signature-input{display:block;box-sizing:border-box;width:100%;min-height:46px;border:1px solid #52525b;border-radius:10px;background:#18181b;padding:11px 13px;color:#f4f4f5;font:inherit;font-size:14px;outline:none;transition:border-color .15s ease,box-shadow .15s ease}
        .agreement-signature-input::placeholder{color:#71717a}
        .agreement-signature-input:focus{border-color:#14b8a6;box-shadow:0 0 0 3px rgb(20 184 166 / 16%)}
        .agreement-signature-error{margin:0;color:#fda4af;font-size:13px;font-weight:550}
        .agreement-signature-note{margin:4px 0 0;border-left:3px solid #0f766e;border-radius:4px;background:#202126;padding:10px 12px;color:#a1a1aa;font-size:12px;line-height:1.55}
        .agreement-actions{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:10px;margin-top:6px;border-top:1px solid rgb(255 255 255 / 10%);padding-top:16px}
        html:not(.dark) .agreement-signature-label{color:#111827}
        html:not(.dark) .agreement-signature-match{color:#64748b}
        html:not(.dark) .agreement-signature-match strong{color:#1f2937}
        html:not(.dark) .agreement-signature-input{border-color:#cbd5e1;background:#fff;color:#111827}
        html:not(.dark) .agreement-signature-input::placeholder{color:#94a3b8}
        html:not(.dark) .agreement-signature-note{background:#f8fafc;color:#64748b}
        html:not(.dark) .deed-upload-panel{border-color:#d1d5db;background:#f8fafc;color:#111827}
        html:not(.dark) .deed-upload-icon{border-color:#99f6e4;background:#f0fdfa;color:#0f766e}
        html:not(.dark) .deed-upload-subtitle,html:not(.dark) .deed-dropzone-help{color:#6b7280}
        html:not(.dark) .deed-dropzone{border-color:#cbd5e1;background:#fff}
        html:not(.dark) .deed-dropzone:hover,html:not(.dark) .deed-dropzone:focus-within{border-color:#0f766e;background:#f0fdfa}
        html:not(.dark) .deed-browse-button{border-color:#cbd5e1;background:#fff;color:#111827}
        html:not(.dark) .deed-selected-file{color:#0f766e}
        @media(max-width:600px){.deed-upload-panel{padding:15px}.deed-dropzone{min-height:165px;padding:18px 12px}}
    </style>
    <script>
        (() => {
            const input = document.getElementById('title_deed_document');
            const zone = document.getElementById('title-deed-dropzone');
            const name = document.getElementById('title-deed-name');
            const prompt = document.getElementById('title-deed-prompt');
            const browse = document.getElementById('title-deed-browse');
            if (!input || !zone || !name) return;

            const showFile = (file) => {
                name.textContent = file ? `Selected: ${file.name}` : '';
                name.style.display = file ? 'block' : 'none';
                if (prompt) prompt.textContent = file ? 'File ready to upload' : 'Choose a file or drag and drop it here';
                if (browse) browse.textContent = file ? 'Choose a different file' : 'Browse files';
            };

            input.addEventListener('change', () => showFile(input.files?.[0] ?? null));
            ['dragenter', 'dragover'].forEach((eventName) => zone.addEventListener(eventName, (event) => {
                event.preventDefault();
                zone.classList.add('is-dragging');
            }));
            ['dragleave', 'drop'].forEach((eventName) => zone.addEventListener(eventName, (event) => {
                event.preventDefault();
                zone.classList.remove('is-dragging');
            }));
            zone.addEventListener('drop', (event) => {
                const file = event.dataTransfer?.files?.[0];
                if (!file) return;
                const transfer = new DataTransfer();
                transfer.items.add(file);
                input.files = transfer.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));
            });
        })();
    </script>
@endonce
