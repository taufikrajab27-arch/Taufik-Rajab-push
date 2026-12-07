const setup = document.querySelector(".meeting-setup-body");

if (setup) {
  const roomCode = setup.dataset.roomCode;
  const storageKey = `edustream-meeting-device:${roomCode}`;
  const previewVideo = document.querySelector("[data-device-preview]");
  const placeholder = document.querySelector("[data-device-placeholder]");
  const feedback = document.querySelector("[data-device-feedback]");
  const startButton = document.querySelector("[data-start-preview]");
  const micToggle = document.querySelector("[data-toggle-preview-mic]");
  const cameraToggle = document.querySelector("[data-toggle-preview-camera]");
  const cameraSelect = document.querySelector("[data-camera-device]");
  const microphoneSelect = document.querySelector("[data-microphone-device]");
  const speakerSelect = document.querySelector("[data-speaker-device]");
  const speakerTest = document.querySelector("[data-test-speaker]");
  const microphoneLevel = document.querySelector("[data-microphone-level]");
  const microphoneHint = document.querySelector("[data-microphone-hint]");
  const joinButton = document.querySelector("[data-join-room]");
  const saved = (() => {
    try {
      return JSON.parse(sessionStorage.getItem(storageKey) ?? "{}");
    } catch {
      return {};
    }
  })();
  let stream = null;
  let audioContext = null;
  let analyser = null;
  let animationFrame = 0;
  let micMuted = saved.micMuted ?? setup.dataset.defaultMicMuted === "1";
  let cameraEnabled = saved.cameraEnabled ?? setup.dataset.defaultCamera === "1";
  let noiseMode = saved.noiseMode ?? (saved.aiNoiseEnabled ? "ai" : "normal");
  let restarting = false;
  const noiseModeSelect = document.querySelector("[data-noise-mode]");

  function showFeedback(message, state = "info") {
    feedback.textContent = message;
    feedback.dataset.state = state;
  }

  function setOptions(select, devices, kind, fallbackLabel) {
    const selected = select.value || saved[kind] || "";
    select.replaceChildren(new Option(fallbackLabel, ""));
    for (const device of devices) {
      const option = new Option(device.label || `${fallbackLabel} ${select.options.length}`, device.deviceId);
      select.add(option);
    }
    if ([...select.options].some((option) => option.value === selected)) {
      select.value = selected;
    }
    select.disabled = devices.length === 0;
  }

  async function refreshDevices() {
    if (!navigator.mediaDevices?.enumerateDevices) {
      showFeedback("Browser ini tidak mendukung pemilihan perangkat meeting.", "error");
      return;
    }
    const devices = await navigator.mediaDevices.enumerateDevices();
    setOptions(cameraSelect, devices.filter((device) => device.kind === "videoinput"), "cameraId", "Kamera bawaan");
    setOptions(microphoneSelect, devices.filter((device) => device.kind === "audioinput"), "microphoneId", "Mikrofon bawaan");
    setOptions(speakerSelect, devices.filter((device) => device.kind === "audiooutput"), "speakerId", "Speaker bawaan");
    speakerTest.disabled = !window.AudioContext;
  }

  function updateToggleButtons() {
    micToggle.querySelector("img").src = micMuted ? "mic-off.png?v=transparent-1" : "mic-on.png?v=transparent-1";
    micToggle.querySelector("span").textContent = micMuted ? "Mikrofon mati" : "Mikrofon aktif";
    micToggle.setAttribute("aria-pressed", String(!micMuted));
    cameraToggle.querySelector("img").src = cameraEnabled ? "camera-on.png?v=transparent-1" : "camera-off.png?v=transparent-1";
    cameraToggle.querySelector("span").textContent = cameraEnabled ? "Kamera aktif" : "Kamera mati";
    cameraToggle.setAttribute("aria-pressed", String(cameraEnabled));
    for (const track of stream?.getAudioTracks() ?? []) {
      track.enabled = !micMuted;
    }
    for (const track of stream?.getVideoTracks() ?? []) {
      track.enabled = cameraEnabled;
    }
    for (const track of stream?.getAudioTracks() ?? []) {
      void track.applyConstraints({
        noiseSuppression: noiseMode === "normal",
        echoCancellation: true,
        autoGainControl: true,
      }).catch(() => {});
    }
    if (noiseModeSelect) {
      noiseModeSelect.value = noiseMode;
    }
    placeholder.hidden = Boolean(stream && cameraEnabled);
  }

  function stopMicrophoneMeter() {
    cancelAnimationFrame(animationFrame);
    animationFrame = 0;
    microphoneLevel.style.width = "0%";
    if (audioContext) {
      void audioContext.close();
      audioContext = null;
      analyser = null;
    }
  }

  async function startMicrophoneMeter() {
    stopMicrophoneMeter();
    if (!stream?.getAudioTracks().some((track) => track.readyState === "live")) {
      microphoneHint.textContent = "Mikrofon tidak tersedia. Periksa perangkat atau izinnya.";
      return;
    }
    audioContext = new AudioContext();
    await audioContext.resume();
    const source = audioContext.createMediaStreamSource(stream);
    analyser = audioContext.createAnalyser();
    analyser.fftSize = 256;
    source.connect(analyser);
    const samples = new Uint8Array(analyser.fftSize);
    microphoneHint.textContent = "Bicaralah untuk melihat level mikrofon.";
    const drawLevel = () => {
      if (!analyser) return;
      analyser.getByteTimeDomainData(samples);
      let sum = 0;
      for (const sample of samples) {
        const normalized = (sample - 128) / 128;
        sum += normalized * normalized;
      }
      const level = Math.min(100, Math.round(Math.sqrt(sum / samples.length) * 260));
      microphoneLevel.style.width = `${level}%`;
      animationFrame = requestAnimationFrame(drawLevel);
    };
    drawLevel();
  }

  async function enablePreview() {
    if (!navigator.mediaDevices?.getUserMedia) {
      throw new Error("Browser ini tidak mendukung akses kamera dan mikrofon.");
    }
    if (restarting) return;
    restarting = true;
    startButton.disabled = true;
    showFeedback("Meminta izin kamera dan mikrofon...");
    const previousStream = stream;
    try {
      const nextStream = await navigator.mediaDevices.getUserMedia({
        audio: {
          ...(microphoneSelect.value ? { deviceId: { exact: microphoneSelect.value } } : {}),
          noiseSuppression: noiseMode === "normal",
          echoCancellation: true,
          autoGainControl: true,
        },
        video: cameraSelect.value ? { deviceId: { exact: cameraSelect.value } } : true,
      });
      stream = nextStream;
      previewVideo.srcObject = nextStream;
      previousStream?.getTracks().forEach((track) => track.stop());
      await refreshDevices();
      updateToggleButtons();
      await startMicrophoneMeter();
      startButton.textContent = "Perbarui pratinjau";
      showFeedback("Perangkat siap. Periksa kamera, mikrofon, dan speaker.");
    } catch (error) {
      nextStop(previousStream);
      const reason = error.name === "NotAllowedError"
        ? "Izin kamera atau mikrofon ditolak. Izinkan akses perangkat dari pengaturan situs browser."
        : error.name === "NotFoundError"
          ? "Kamera atau mikrofon tidak ditemukan. Periksa koneksi perangkat."
          : error.name === "NotReadableError"
            ? "Perangkat sedang dipakai aplikasi lain. Tutup aplikasi tersebut lalu coba lagi."
            : error.message || "Perangkat tidak dapat diakses.";
      showFeedback(reason, "error");
      throw error;
    } finally {
      restarting = false;
      startButton.disabled = false;
    }
  }

  function nextStop(previousStream) {
    if (!stream) {
      previousStream?.getTracks().forEach((track) => track.stop());
    }
  }

  async function testSpeaker() {
    speakerTest.disabled = true;
    let testContext;
    try {
      if (!window.AudioContext) {
        throw new Error("Browser ini tidak mendukung uji speaker.");
      }
      testContext = new AudioContext();
      if (speakerSelect.value) {
        if (typeof testContext.setSinkId !== "function") {
          throw new Error("Pemilihan speaker tidak didukung browser ini. Gunakan speaker bawaan.");
        }
        await testContext.setSinkId(speakerSelect.value);
      }
      await testContext.resume();
      const oscillator = testContext.createOscillator();
      const gain = testContext.createGain();
      oscillator.frequency.value = 440;
      gain.gain.setValueAtTime(0.08, testContext.currentTime);
      gain.gain.exponentialRampToValueAtTime(0.001, testContext.currentTime + 0.45);
      oscillator.connect(gain).connect(testContext.destination);
      oscillator.start();
      oscillator.stop(testContext.currentTime + 0.45);
      showFeedback("Memutar nada uji. Apakah terdengar dari speaker yang dipilih?");
      await new Promise((resolve) => window.setTimeout(resolve, 500));
    } catch (error) {
      showFeedback(error.message, "error");
    } finally {
      await testContext?.close();
      speakerTest.disabled = false;
    }
  }

  async function saveAndJoin() {
    const settings = {
      cameraId: cameraSelect.value,
      microphoneId: microphoneSelect.value,
      speakerId: speakerSelect.value,
      cameraEnabled,
      micMuted,
      noiseMode,
      noiseReduction: noiseMode === "normal",
      aiNoiseEnabled: noiseMode === "ai",
    };
    try {
      sessionStorage.setItem(storageKey, JSON.stringify(settings));
    } catch {
      showFeedback("Pilihan perangkat tidak dapat disimpan di browser ini.", "error");
      return;
    }
    stopMicrophoneMeter();
    stream?.getTracks().forEach((track) => track.stop());
    joinButton.disabled = true;
    joinButton.textContent = "Membuka ruang...";
    const returnToMeeting = setup.dataset.returnToMeeting === "1";
    window.location.assign(
      `meeting.php?code=${encodeURIComponent(roomCode)}${returnToMeeting ? "&return=meeting" : ""}&start=1`,
    );
  }

  startButton.addEventListener("click", () => {
    enablePreview().catch(() => {});
  });
  micToggle.addEventListener("click", () => {
    micMuted = !micMuted;
    updateToggleButtons();
  });
  cameraToggle.addEventListener("click", () => {
    cameraEnabled = !cameraEnabled;
    updateToggleButtons();
  });
  noiseModeSelect?.addEventListener("change", () => {
    noiseMode = noiseModeSelect.value === "ai" ? "ai" : "normal";
    updateToggleButtons();
  });
  speakerTest.addEventListener("click", testSpeaker);
  joinButton.addEventListener("click", saveAndJoin);

  for (const select of [cameraSelect, microphoneSelect]) {
    select.addEventListener("change", () => {
      if (stream) enablePreview().catch(() => {});
    });
  }
  speakerSelect.addEventListener("change", () => {
    if (speakerSelect.value && window.AudioContext && typeof AudioContext.prototype.setSinkId !== "function") {
      showFeedback("Browser ini tidak mendukung pemilihan speaker. Speaker bawaan akan digunakan.", "error");
    }
  });

  refreshDevices().catch((error) => {
    showFeedback(`Daftar perangkat tidak dapat dimuat: ${error.message}`, "error");
  });
  updateToggleButtons();
  window.addEventListener("pagehide", () => {
    stopMicrophoneMeter();
    stream?.getTracks().forEach((track) => track.stop());
  }, { once: true });
}
