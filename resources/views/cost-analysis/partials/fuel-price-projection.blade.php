{{-- Fuel price monitoring and scenario projection. Read-only; nothing here is stored. --}}
<section class="cost-chart-card fuel-price-monitoring" id="fuelPriceMonitoring" aria-labelledby="fuelPriceMonitoringHeading">
  <h4 id="fuelPriceMonitoringHeading">Fuel Price Monitoring</h4>
  <p class="cost-availability-note">
    Fleet-recorded fuel transaction prices, not live or national market prices. Each fuel type is shown separately; diesel and gasoline are never combined. Dates are transaction dates.
  </p>
  <p class="cost-chart-empty" id="fuelPriceStatus" role="status">Select the Energy Analytics view to load recorded prices.</p>
  <div class="table-responsive">
    <table class="table table-sm" id="fuelPriceTable" hidden>
      <thead>
        <tr>
          <th scope="col">Fuel type</th>
          <th scope="col">Records</th>
          <th scope="col">Latest price</th>
          <th scope="col">Simple average</th>
          <th scope="col">Volume-weighted average</th>
          <th scope="col">Min / Max</th>
          <th scope="col">Change in period</th>
          <th scope="col">Litres</th>
          <th scope="col">Expenditure</th>
        </tr>
      </thead>
      <tbody></tbody>
    </table>
  </div>
</section>

<section class="cost-chart-card fuel-projection" id="fuelProjection" aria-labelledby="fuelProjectionHeading">
  <h4 id="fuelProjectionHeading">Fuel Cost Scenario Projection</h4>
  <p class="cost-availability-note">
    A scenario calculation from the assumptions you enter. It is not a forecast or an AI prediction. Projected values are labelled separately from actual recorded expenses.
  </p>
  <div class="fuel-projection-form" id="fuelProjectionForm">
    <label>Fuel type
      <select name="fuel_type" class="form-select form-select-sm">
        @foreach (array_keys(\App\Models\FuelLog::FUEL_FAMILIES) as $fuelType)
          <option value="{{ $fuelType }}">{{ $fuelType }}</option>
        @endforeach
      </select>
    </label>
    <label>Baseline price
      <select name="baseline_source" class="form-select form-select-sm">
        <option value="latest_recorded">Latest recorded price</option>
        <option value="volume_weighted">Volume-weighted average (history window)</option>
        <option value="manual">Enter a price (assumption)</option>
      </select>
    </label>
    <label>Baseline price (PHP / L)
      <input type="number" name="baseline_price" class="form-control form-control-sm" min="0.01" step="0.01" placeholder="Only for an entered price">
    </label>
    <label>Consumption
      <select name="consumption_source" class="form-select form-select-sm">
        <option value="historical">Recorded monthly average</option>
        <option value="manual">Enter monthly litres (assumption)</option>
      </select>
    </label>
    <label>History window
      <select name="lookback_months" class="form-select form-select-sm">
        @foreach (config('fleet_fuel_analytics.history_lookback_months') as $months)
          <option value="{{ $months }}" @selected($months === 3)>Last {{ $months }} complete month{{ $months === 1 ? '' : 's' }}</option>
        @endforeach
      </select>
    </label>
    <label>Monthly litres
      <input type="number" name="monthly_liters" class="form-control form-control-sm" min="0.01" step="0.01" placeholder="Only for entered consumption">
    </label>
    <label>Price change type
      <select name="increase_type" class="form-select form-select-sm">
        <option value="per_liter">PHP per litre</option>
        <option value="percent">Percent</option>
      </select>
    </label>
    <label>Price change
      <input type="number" name="increase_value" class="form-control form-control-sm" step="0.01" required placeholder="e.g. 2.50">
    </label>
    <label>Projection period
      <select name="months" class="form-select form-select-sm">
        @foreach (config('fleet_fuel_analytics.projection_periods_months') as $months)
          <option value="{{ $months }}">{{ $months }} month{{ $months === 1 ? '' : 's' }}</option>
        @endforeach
      </select>
    </label>
    <label class="form-check">
      <input type="checkbox" name="include_budget" value="1" class="form-check-input">
      Compare with Finance budget (read-only)
    </label>
    <button type="button" class="btn btn-sm btn-primary" id="fuelProjectionRun">Calculate scenario</button>
  </div>
  <div id="fuelProjectionResult" aria-live="polite"></div>
</section>
