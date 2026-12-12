@props(['prefix', 'editing' => false])

{{--
    Internal registration and insurance record fields shared by the add and edit vehicle modals.
    Values are entered from the vehicle's documents; nothing here is verified with the LTO.
--}}
<div class="vehicle-form-section-title full-width" data-registration-section>
  <span>Registration &amp; Insurance Records</span>
</div>

<div class="form-group full-width" data-registration-section>
  <small class="form-hint" id="{{ $prefix }}RegistrationWorkflowHint" data-registration-workflow-hint>
    Select the vehicle condition to see which registration details to record.
  </small>
  <small class="form-hint">
    Internal Fleet records only. A recorded date or reference is not an LTO verification. A conduction sticker or temporary identifier is not proof of road authorization and does not replace a required plate number.
  </small>
</div>

<div class="form-group" data-registration-section>
  <label for="{{ $prefix }}ConductionSticker">Conduction Sticker / Temporary ID</label>
  <input type="text" id="{{ $prefix }}ConductionSticker" maxlength="50" autocomplete="off" />
</div>

<div class="form-group" data-registration-section>
  <label for="{{ $prefix }}MvFileNumber">MV File Number</label>
  <input type="text" id="{{ $prefix }}MvFileNumber" maxlength="50" autocomplete="off" />
</div>

<div class="form-group" data-registration-section data-registration-engine-field>
  <label for="{{ $prefix }}EngineNumber">Engine Number</label>
  <input type="text" id="{{ $prefix }}EngineNumber" maxlength="50" autocomplete="off" />
</div>

<div class="form-group" data-registration-section>
  <label for="{{ $prefix }}ChassisNumber">Chassis / VIN</label>
  <input type="text" id="{{ $prefix }}ChassisNumber" maxlength="50" autocomplete="off" />
</div>

<div class="form-group" data-registration-section>
  <label for="{{ $prefix }}RegistrationRecordStatus">Registration Record</label>
  <select id="{{ $prefix }}RegistrationRecordStatus">
    <option value="">Not recorded</option>
    @foreach(\App\Models\Vehicle::REGISTRATION_RECORD_STATUSES as $value => $label)
      <option value="{{ $value }}">{{ $label }}</option>
    @endforeach
  </select>
</div>

<div class="form-group" data-registration-section>
  <label for="{{ $prefix }}RegistrationDate">Registration Date</label>
  <input type="date" id="{{ $prefix }}RegistrationDate" />
</div>

<div class="form-group" data-registration-section>
  <label for="{{ $prefix }}RegistrationExpiry">Registration Expiry</label>
  <input type="date" id="{{ $prefix }}RegistrationExpiry" />
</div>

<div class="form-group" data-registration-section>
  <label for="{{ $prefix }}CrNumber">Certificate of Registration (CR) No.</label>
  <input type="text" id="{{ $prefix }}CrNumber" maxlength="50" autocomplete="off" />
</div>

<div class="form-group" data-registration-section>
  <label for="{{ $prefix }}OrNumber">Official Receipt (OR) No.</label>
  <input type="text" id="{{ $prefix }}OrNumber" maxlength="50" autocomplete="off" />
</div>

@if($editing)
  <div class="form-group" data-registration-section>
    <label for="{{ $prefix }}InsuranceExpiry">Insurance Expiry</label>
    <input type="date" id="{{ $prefix }}InsuranceExpiry" />
  </div>
@endif

<div class="form-group" data-registration-section>
  <label for="{{ $prefix }}InsurancePolicyNumber">Insurance Policy No.</label>
  <input type="text" id="{{ $prefix }}InsurancePolicyNumber" maxlength="100" autocomplete="off" />
</div>

<div class="form-group" data-registration-section data-second-hand-field>
  <label for="{{ $prefix }}OwnershipTransferStatus">Ownership Transfer</label>
  <select id="{{ $prefix }}OwnershipTransferStatus">
    <option value="">Not recorded</option>
    @foreach(\App\Models\Vehicle::OWNERSHIP_TRANSFER_STATUSES as $value => $label)
      <option value="{{ $value }}">{{ $label }}</option>
    @endforeach
  </select>
</div>

<div class="form-group" data-registration-section data-second-hand-field data-transfer-completed-field>
  <label for="{{ $prefix }}OwnershipTransferCompletedAt">Transfer Completed On</label>
  <input type="date" id="{{ $prefix }}OwnershipTransferCompletedAt" />
</div>

@if($editing)
  <div class="form-group full-width" data-registration-section>
    <label for="{{ $prefix }}RegistrationChangeReason">Reason for Correction</label>
    <input type="text" id="{{ $prefix }}RegistrationChangeReason" maxlength="500" placeholder="Required when replacing or clearing a recorded value (renewals need no reason)" />
  </div>
@endif
