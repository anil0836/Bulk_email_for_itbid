@extends('layouts.app')

@section('content')
<div class="container-fluid py-4">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h4 class="fw-bold text-zinc-900 mb-1">Upload Lead &amp; Contact</h4>
                    <p class="text-zinc-500 mb-0" style="font-size: 0.875rem;">
                        Upload a CSV or Excel (<code>.xlsx</code>) file with the required columns.
                    </p>
                </div>
                <a href="{{ route('leads_contacts.upload.template') }}" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-download me-1"></i> Download Sample CSV
                </a>
            </div>

            @if(session('success'))
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="bi bi-check-circle me-1"></i> {{ session('success') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif

            @if(session('error'))
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="bi bi-exclamation-triangle me-1"></i> {{ session('error') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif

            @if($errors->any())
                <div class="alert alert-danger">
                    <ul class="mb-0">
                        @foreach($errors->all() as $err)
                            <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body p-4">
                    <form action="{{ route('leads_contacts.upload.store') }}" method="POST" enctype="multipart/form-data">
                        @csrf
                        <div class="mb-3">
                            <label for="file" class="form-label fw-semibold text-zinc-800">Select CSV or Excel File</label>
                            <input type="file" class="form-control" id="file" name="file" accept=".csv,.txt,.xlsx" required>
                            <div class="form-text">Supported formats: <code>.csv</code>, <code>.xlsx</code> (Max 10MB).</div>
                        </div>

                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-cloud-upload me-1"></i> Upload &amp; Import
                        </button>
                    </form>
                </div>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white border-bottom py-3">
                    <h6 class="mb-0 fw-semibold text-zinc-900">Required Columns</h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered mb-0" style="font-size: 0.85rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>Category</th>
                                    <th>FirstName</th>
                                    <th>LastName</th>
                                    <th>Email</th>
                                    <th>Country</th>
                                    <th>Type</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>Buyer</td>
                                    <td>Amy</td>
                                    <td>Jordan</td>
                                    <td>info@salesforce.com</td>
                                    <td>United States</td>
                                    <td>Lead</td>
                                </tr>
                                <tr>
                                    <td>Supplier</td>
                                    <td>Ayaan</td>
                                    <td>Nurul</td>
                                    <td>ayaanresources@gmail.com</td>
                                    <td>Malaysia</td>
                                    <td>Contact</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
