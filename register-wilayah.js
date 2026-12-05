const provinceSelect = document.querySelector("#province");
const regencySelect = document.querySelector("#regency");
const districtSelect = document.querySelector("#district");
const villageSelect = document.querySelector("#village");
const provinceNameInput = document.querySelector("#province-name");
const regencyNameInput = document.querySelector("#regency-name");
const districtNameInput = document.querySelector("#district-name");
const villageNameInput = document.querySelector("#village-name");
const locationError = document.querySelector("#location-error");
const registrationForm = document.querySelector("form[data-auth-form]");
const apiEndpoint = "wilayah-api.php";

if (provinceSelect && regencySelect && districtSelect && villageSelect && registrationForm) {
  let regencyRequestId = 0;
  let districtRequestId = 0;
  let villageRequestId = 0;

  function showLocationError(message) {
    locationError.textContent = message;
    locationError.hidden = !message;
  }

  async function fetchRegionList(type, code = "") {
    const parameters = new URLSearchParams({ type });
    if (code) {
      parameters.set("code", code);
    }

    const response = await fetch(`${apiEndpoint}?${parameters}`, {
      headers: { Accept: "application/json" },
    });

    if (!response.ok) {
      throw new Error("Wilayah API request failed");
    }

    const result = await response.json();
    if (!Array.isArray(result.data)) {
      throw new Error("Wilayah API response is invalid");
    }

    return result.data;
  }

  function updateSelectedName(select, nameInput) {
    nameInput.value = select.selectedOptions[0]?.textContent ?? "";
  }

  function resetDistrictAndVillage() {
    districtRequestId += 1;
    villageRequestId += 1;
    districtSelect.dataset.selected = "";
    villageSelect.dataset.selected = "";
    districtSelect.disabled = true;
    villageSelect.disabled = true;
    districtSelect.replaceChildren(new Option("Pilih kabupaten/kota terlebih dahulu", ""));
    villageSelect.replaceChildren(new Option("Pilih kecamatan terlebih dahulu", ""));
    districtNameInput.value = "";
    villageNameInput.value = "";
  }

  async function loadVillages(districtCode, selectedVillageCode = "") {
    const requestId = ++villageRequestId;
    villageSelect.disabled = true;
    villageSelect.replaceChildren(new Option("Memuat desa/kelurahan...", ""));
    villageNameInput.value = "";

    try {
      const villages = await fetchRegionList("villages", districtCode);
      if (requestId !== villageRequestId) return;

      villageSelect.replaceChildren(new Option("Pilih desa/kelurahan", ""));
      villages.forEach((village) => villageSelect.add(new Option(village.name, village.code)));
      villageSelect.disabled = false;

      if (villages.some((village) => village.code === selectedVillageCode)) {
        villageSelect.value = selectedVillageCode;
      }
      updateSelectedName(villageSelect, villageNameInput);
      showLocationError("");
    } catch {
      if (requestId === villageRequestId) {
        villageSelect.replaceChildren(new Option("Data desa/kelurahan gagal dimuat", ""));
        showLocationError("Data desa/kelurahan gagal dimuat. Periksa koneksi internet lalu pilih ulang kecamatan.");
      }
    }
  }

  async function loadDistricts(regencyCode, selectedDistrictCode = "", selectedVillageCode = "") {
    resetDistrictAndVillage();
    const requestId = ++districtRequestId;
    districtSelect.disabled = true;
    districtSelect.replaceChildren(new Option("Memuat kecamatan...", ""));

    try {
      const districts = await fetchRegionList("districts", regencyCode);
      if (requestId !== districtRequestId) return;

      districtSelect.replaceChildren(new Option("Pilih kecamatan", ""));
      districts.forEach((district) => districtSelect.add(new Option(district.name, district.code)));
      districtSelect.disabled = false;

      if (districts.some((district) => district.code === selectedDistrictCode)) {
        districtSelect.value = selectedDistrictCode;
        updateSelectedName(districtSelect, districtNameInput);
        await loadVillages(selectedDistrictCode, selectedVillageCode);
      } else {
        updateSelectedName(districtSelect, districtNameInput);
      }
      showLocationError("");
    } catch {
      if (requestId === districtRequestId) {
        districtSelect.replaceChildren(new Option("Data kecamatan gagal dimuat", ""));
        showLocationError("Data kecamatan gagal dimuat. Periksa koneksi internet lalu pilih ulang kabupaten/kota.");
      }
    }
  }

  async function loadRegencies(provinceCode, selectedRegencyCode = "", selectedDistrictCode = "", selectedVillageCode = "") {
    const requestId = ++regencyRequestId;
    regencySelect.disabled = true;
    regencySelect.replaceChildren(new Option("Memuat kabupaten/kota...", ""));
    regencyNameInput.value = "";
    resetDistrictAndVillage();

    try {
      const regencies = await fetchRegionList("regencies", provinceCode);
      if (requestId !== regencyRequestId) return;

      regencySelect.replaceChildren(new Option("Pilih kabupaten/kota", ""));
      regencies.forEach((regency) => regencySelect.add(new Option(regency.name, regency.code)));
      regencySelect.disabled = false;

      if (regencies.some((regency) => regency.code === selectedRegencyCode)) {
        regencySelect.value = selectedRegencyCode;
        updateSelectedName(regencySelect, regencyNameInput);
        await loadDistricts(selectedRegencyCode, selectedDistrictCode, selectedVillageCode);
      } else {
        updateSelectedName(regencySelect, regencyNameInput);
      }
      showLocationError("");
    } catch {
      if (requestId === regencyRequestId) {
        regencySelect.replaceChildren(new Option("Data kabupaten/kota gagal dimuat", ""));
        showLocationError("Data kabupaten/kota gagal dimuat. Periksa koneksi internet lalu pilih ulang provinsi.");
      }
    }
  }

  async function loadProvinces() {
    try {
      const provinces = await fetchRegionList("provinces");
      provinceSelect.replaceChildren(new Option("Pilih provinsi", ""));
      provinces.forEach((province) => provinceSelect.add(new Option(province.name, province.code)));
      provinceSelect.disabled = false;

      const selectedProvinceCode = provinceSelect.dataset.selected;
      if (provinces.some((province) => province.code === selectedProvinceCode)) {
        provinceSelect.value = selectedProvinceCode;
        updateSelectedName(provinceSelect, provinceNameInput);
        await loadRegencies(selectedProvinceCode, regencySelect.dataset.selected, districtSelect.dataset.selected, villageSelect.dataset.selected);
      }
    } catch {
      provinceSelect.replaceChildren(new Option("Data provinsi gagal dimuat", ""));
      showLocationError("Data provinsi gagal dimuat. Periksa koneksi internet lalu muat ulang halaman.");
    }
  }

  provinceSelect.addEventListener("change", () => {
    regencyRequestId += 1;
    updateSelectedName(provinceSelect, provinceNameInput);
    regencySelect.dataset.selected = "";
    regencySelect.disabled = true;
    regencySelect.replaceChildren(new Option("Pilih kabupaten/kota", ""));
    regencyNameInput.value = "";
    resetDistrictAndVillage();
    showLocationError("");

    if (provinceSelect.value) loadRegencies(provinceSelect.value);
  });

  regencySelect.addEventListener("change", () => {
    updateSelectedName(regencySelect, regencyNameInput);
    districtSelect.dataset.selected = "";
    villageSelect.dataset.selected = "";
    resetDistrictAndVillage();
    showLocationError("");

    if (regencySelect.value) loadDistricts(regencySelect.value);
  });

  districtSelect.addEventListener("change", () => {
    updateSelectedName(districtSelect, districtNameInput);
    villageSelect.dataset.selected = "";
    villageSelect.disabled = true;
    villageSelect.replaceChildren(new Option("Pilih desa/kelurahan", ""));
    villageNameInput.value = "";

    if (districtSelect.value) loadVillages(districtSelect.value);
  });

  villageSelect.addEventListener("change", () => updateSelectedName(villageSelect, villageNameInput));

  registrationForm.addEventListener("submit", (event) => {
    const fields = [provinceSelect, regencySelect, districtSelect, villageSelect];
    if (fields.some((field) => field.disabled || !field.value)) {
      event.preventDefault();
      showLocationError("Pilih provinsi, kabupaten/kota, kecamatan, dan desa/kelurahan terlebih dahulu.");
    }
  });

  loadProvinces();
}