@extends('reports.layout')
@php
    use Illuminate\Support\Facades\Storage;
@endphp
@section('content')

    <div id="header">
        <table width="100%" style="border: 0; border-collapse: collapse;">
            <tr>
                <td width="50%" style="text-align: left; border: 0; padding: 0;">
                    <b>AUDIT REPORT</b>
                </td>
                <td width="50%" style="text-align: right; border: 0; padding: 0;">
                    <b>CONFIDENTIAL</b>
                </td>
            </tr>
        </table>


    </div>
    <div id="footer">
        <table width="100%" style="border: 0; border-collapse: collapse;">
            <tr>
                <td width="50%" style="text-align: left; border: 0; padding: 0;">
                    Created on {{ date('Y-m-d') }}
                </td>
                <td width="50%" style="text-align: right; border: 0; padding: 0;">
                    <p class="page" style="margin-right: 5px"><?php $PAGE_NUM ?></p>
                </td>
            </tr>
        </table>
    </div>
    <div id="content">


        <div style="margin-top: 100px">
        <center><h1>Audit Report</h1></center>

        <br><br>
            @php
                $defaultLogoPath = public_path('img/logo.png');
                $customLogo = \App\Services\StoredPath::reportLogo();
                $tempPath = null;
                
                if ($customLogo && Storage::disk(config('filesystems.default'))->exists($customLogo)) {
                    $storage = Storage::disk(config('filesystems.default'));
                    
                    // Create a temporary directory if it doesn't exist
                    $tempDir = storage_path('app/temp');
                    if (!file_exists($tempDir)) {
                        mkdir($tempDir, 0755, true);
                    }
                    
                    // Generate a unique temporary file name
                    $tempPath = $tempDir . '/temp_logo_' . uniqid() . '_' . basename($customLogo);
                    
                    // Download and store the file temporarily
                    $fileContents = $storage->get($customLogo);
                    file_put_contents($tempPath, $fileContents);
                    
                    $logoPath = $tempPath;
                } else {
                    $logoPath = $defaultLogoPath;
                }
                
                // Register a shutdown function to clean up the temporary file
                if ($tempPath) {
                    register_shutdown_function(function() use ($tempPath) {
                        if (file_exists($tempPath)) {
                            unlink($tempPath);
                        }
                    });
                }
            @endphp
        <center>
        <img style="max-width: 350px" src="{{ $logoPath }}" alt="Report Logo">
        </center>
        <br><br>
        <center><h2>{{ $audit->title }}</h2></center>
        <center>Audit Date: {{ $audit->start_date->toDateString() }} - {{ $audit->end_date->toDateString() }}</center>
        </div>




        <div class="page-break"></div>

        <center><h2>Audit Controls Summary</h2></center>
        <p>The following table depicts all the controls tested in this audit. Each completed
        control in the table was assessed for both applicability of the control and the effectiveness
        of it's implementation. Evidence was collected during the period of performance and includes
        interviews, observations, and document reviews.
        </p>

        <table class="table table-striped" width="100%" border="1">
            <thead>
            <tr>
                <th>Control</th>
                <th>Status</th>
                <th>Applicability</th>
                <th>Effectiveness</th>
            </tr>
            </thead>
            <tbody>
            @foreach($auditItems as $item)
                <tr>
                    <td>{{ $item->subject()->code ?? 'N/A' }}</td>
                    <td class="{{ strtolower(str_replace(' ', '', $item->status->value)) }}">{{$item->status->value }}</td>
                    <td class="{{ strtolower(str_replace(' ', '', $item->applicability->value)) }}">{{ $item->applicability->value }}</td>
                    <td class="{{ strtolower(str_replace(' ', '', $item->effectiveness->value)) }}">{{ $item->effectiveness->value }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>

        <br><br>
            <div class="page-break"></div>
        <center><h2>Audit Controls Details</h2></center>

        @foreach($auditItems as $item)
            @php $subject = $item->subject(); @endphp

            <table border="1" width="100%">
                <tr>
                    <td style="width:25%;">{{ $subject->code ?? 'N/A' }}</td>
                    <td style="width:25%;"
                        class="{{ strtolower(str_replace(' ', '', $item->status->value)) }}">{{$item->status->value}}</td>
                    <td style="width:25%;"
                        class="{{ strtolower(str_replace(' ', '', $item->applicability->value)) }}">{{$item->applicability->value}}</td>
                    <td style="width:25%;"
                        class="{{ strtolower(str_replace(' ', '', $item->effectiveness->value)) }}">{{$item->effectiveness->value}}</td>
                </tr>
                <tr>
                    <td style="width:25%;">Standard</td>
                    <td colspan="3">{{ $subject->standard->name ?? 'N/A' }}</td>
                </tr>
                <tr>
                    <td>Control</td>
                    <td colspan="3">{{ $subject?->code }} {{ $subject?->title }}
                        <br>@safePdfHtml($subject->description ?? $subject?->details)</td>
                </tr>
                <tr>
                    <td>Auditor Notes</td>
                    <td colspan="3">@safePdfHtml($item->auditor_notes)</td>
                </tr>
                <tr>
                    <td>Implementations</td>
                    <td colspan="3">
                        @foreach($subject->implementations ?? [] as $implementation)
                            @safePdfHtml($implementation->details)
                        @endforeach


                    </td>
                </tr>
                @php
                    $policies = collect();

                    // Get policies from data requests linked to this audit item
                    // Check many-to-many relationship first
                    $dataRequests = \App\Models\DataRequest::whereHas('auditItems', function($q) use ($item) {
                        $q->where('audit_items.id', $item->id);
                    })->orWhere('audit_item_id', $item->id)->with('responses.policyAttachments.policy')->get();

                    foreach ($dataRequests as $dr) {
                        foreach ($dr->responses as $response) {
                            foreach ($response->policyAttachments as $pa) {
                                if ($pa->policy) {
                                    $policies->push($pa->policy);
                                }
                            }
                        }
                    }

                    $policies = $policies->unique('id');
                @endphp
                @if($policies->count() > 0)
                <tr>
                    <td>Relevant Policies</td>
                    <td colspan="3">
                        <ul style="margin: 0; padding-left: 20px;">
                            @foreach($policies as $policy)
                                <li><strong>{{ $policy->code }}</strong> - {{ $policy->name }}</li>
                            @endforeach
                        </ul>
                    </td>
                </tr>
                @endif
            </table>
            <br><br>
        @endforeach

    </div>
@endsection
