const room = document.querySelector(".meeting-room-body");
const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? "";

if (room) {
  const roomCode = room.dataset.roomCode;
  const userId = Number(room.dataset.userId);
  const isHost = room.dataset.isHost === "1";
  const videoGrid = document.querySelector("#meeting-video-grid");
  const localVideo = document.querySelector("[data-local-video]");
  const localPlaceholder = document.querySelector("[data-local-placeholder]");
  const localMicState = document.querySelector("[data-local-mic-state]");
  const feedback = document.querySelector("[data-room-feedback]");
  const startButton = document.querySelector("[data-start-media]");
  const micButton = document.querySelector("[data-toggle-mic]");
  const cameraButton = document.querySelector("[data-toggle-camera]");
  const noiseModeSelect = document.querySelector("[data-noise-mode]");
  const participantList = document.querySelector("[data-participant-list]");
  const participantCount = document.querySelector("[data-participant-count]");
  const emptyParticipants = document.querySelector("[data-empty-participants]");
  const peerConnections = new Map();
  const participantItems = new Map();
  const mediaSettings = (() => {
    try {
      return JSON.parse(sessionStorage.getItem(`edustream-meeting-device:${roomCode}`) ?? "{}");
    } catch {
      return {};
    }
  })();
  let pendingSignals = [];
  let localStream = null;
  let lastSignalId = 0;
  let syncing = false;
  let cameraEnabled = mediaSettings.cameraEnabled ?? room.dataset.defaultCamera === "1";
  let micMuted = mediaSettings.micMuted ?? room.dataset.defaultMicMuted !== "0";
  let noiseMode = mediaSettings.noiseMode
    ?? (mediaSettings.aiNoiseEnabled ? "ai" : "normal");
  let noiseReduction = noiseMode === "normal";
  let aiNoiseEnabled = noiseMode === "ai";
  let aiNoiseProcessor = null;
  let aiAudioContext = null;
  let aiProcessorNode = null;
  let aiOutputStream = null;
  let rawLocalStream = null;
  let hasEnded = false;

  async function applySpeaker(element) {
    if (!mediaSettings.speakerId) {
      return;
    }
    if (typeof element.setSinkId !== "function") {
      showFeedback("Browser ini belum mendukung pemilihan speaker. Speaker bawaan digunakan.", "error");
      return;
    }
    try {
      await element.setSinkId(mediaSettings.speakerId);
    } catch (error) {
      showFeedback(`Speaker pilihan tidak dapat digunakan: ${error.message}`, "error");
    }
  }

  async function sendRequest(payload) {
    const response = await fetch("meeting-api.php", {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        "X-CSRF-Token": csrfToken,
      },
      body: JSON.stringify({ ...payload, room_code: roomCode }),
    });
    const result = await response.json();

    if (!response.ok) {
      if (response.status === 410) {
        hasEnded = true;
      }
      throw new Error(result.error ?? "Koneksi meeting gagal.");
    }

    return result;
  }

  function showFeedback(message, state = "info") {
    feedback.textContent = message;
    feedback.dataset.state = state;
  }

  function setMediaControlsEnabled(enabled) {
    micButton.disabled = !enabled;
    cameraButton.disabled = !enabled;
    noiseModeSelect.disabled = !enabled;
  }

  function updateMediaButtons() {
    micButton.setAttribute("aria-pressed", String(!micMuted));
    micButton.querySelector("[data-mic-icon]").src = micMuted ? "mic-off.png" : "mic-on.png";
    micButton.querySelector("span").textContent = micMuted ? "Aktifkan mic" : "Bisukan mic";
    cameraButton.setAttribute("aria-pressed", String(cameraEnabled));
    cameraButton.querySelector("[data-camera-icon]").src = cameraEnabled ? "camera-on.png" : "camera-off.png";
    cameraButton.querySelector("span").textContent = cameraEnabled ? "Matikan kamera" : "Nyalakan kamera";
    noiseModeSelect.value = noiseMode;
    localMicState.src = micMuted ? "mic-off.png" : "mic-on.png";
    localMicState.hidden = false;
    localMicState.setAttribute("aria-label", micMuted ? "Mikrofon dibisukan" : "Mikrofon aktif");
  }

  function waitForIceGathering(connection) {
    if (connection.iceGatheringState === "complete") {
      return Promise.resolve();
    }

    return new Promise((resolve) => {
      const timeout = window.setTimeout(resolve, 8000);
      connection.addEventListener("icegatheringstatechange", () => {
        if (connection.iceGatheringState === "complete") {
          window.clearTimeout(timeout);
          resolve();
        }
      }, { once: true });
    });
  }

  function participantElement(participant) {
    const key = String(participant.user_id);
    let item = participantItems.get(key);
    if (!item) {
      item = document.createElement("div");
      item.className = "meeting-participant-item";
      const avatar = document.createElement("span");
      avatar.className = "meeting-participant-avatar";
      const name = document.createElement("span");
      name.className = "meeting-participant-name";
      const role = document.createElement("span");
      role.className = "meeting-participant-role";
      item.append(avatar, name, role);
      participantList.append(item);
      participantItems.set(key, item);
    }

    const avatar = item.querySelector(".meeting-participant-avatar");
    if (participant.avatar_path) {
      avatar.innerHTML = `<img src="${participant.avatar_path}" alt="">`;
    } else {
      avatar.textContent = participant.name.trim().charAt(0).toUpperCase() || "?";
    }
    item.querySelector(".meeting-participant-name").textContent = participant.name;
    item.querySelector(".meeting-participant-role").textContent = "";
    return item;
  }

  function removeParticipant(userKey) {
    const item = participantItems.get(userKey);
    if (item) {
      item.remove();
      participantItems.delete(userKey);
    }
    const peer = peerConnections.get(userKey);
    if (peer) {
      peer.connection.close();
      peer.tile?.remove();
      peerConnections.delete(userKey);
    }
  }

  function createPeer(participant) {
    const userKey = String(participant.user_id);
    const existing = peerConnections.get(userKey);
    if (existing) {
      existing.name = participant.name;
      return existing;
    }

    const connection = new RTCPeerConnection({
      iceServers: [{ urls: "stun:stun.l.google.com:19302" }],
    });
    const tile = document.createElement("article");
    tile.className = "meeting-video-tile remote-video-tile";
    const video = document.createElement("video");
    video.autoplay = true;
    video.playsInline = true;
    void applySpeaker(video);
    const placeholder = document.createElement("div");
    placeholder.className = "video-placeholder";
    const avatar = document.createElement("span");
    if (participant.avatar_path) {
      avatar.innerHTML = `<img src="${participant.avatar_path}" alt="">`;
    } else {
      avatar.textContent = participant.name.trim().charAt(0).toUpperCase() || "?";
    }
    placeholder.append(avatar);
    const nameLabel = document.createElement("span");
    nameLabel.className = "meeting-video-name";
    nameLabel.textContent = participant.name;
    tile.append(video, placeholder, nameLabel);
    videoGrid.insertBefore(tile, emptyParticipants);

    const peer = {
      connection,
      tile,
      video,
      name: participant.name,
      offerSent: false,
    };
    peerConnections.set(userKey, peer);

    if (localStream) {
      localStream.getTracks().forEach((track) => connection.addTrack(track, localStream));
    }

    connection.addEventListener("track", (event) => {
      if (event.streams[0]) {
        video.srcObject = event.streams[0];
        placeholder.hidden = true;
      }
    });
    connection.addEventListener("connectionstatechange", () => {
      if (connection.connectionState === "failed") {
        showFeedback(`Koneksi ke ${peer.name} gagal. Coba periksa jaringan atau izin firewall.`, "error");
      }
    });

    return peer;
  }

  async function sendDescription(participantId, type, description) {
    await sendRequest({
      action: "signal",
      recipient_id: participantId,
      signal_type: type,
      payload: description.toJSON(),
    });
  }

  async function initiateOffer(participant) {
    const peer = createPeer(participant);
    if (peer.offerSent || peer.connection.signalingState !== "stable") {
      return;
    }
    peer.offerSent = true;
    try {
      const offer = await peer.connection.createOffer();
      await peer.connection.setLocalDescription(offer);
      await waitForIceGathering(peer.connection);
      await sendDescription(participant.user_id, "offer", peer.connection.localDescription);
    } catch (error) {
      peer.offerSent = false;
      showFeedback(`Tidak dapat memulai koneksi meeting: ${error.message}`, "error");
    }
  }

  async function handleSignal(signal) {
    const peer = peerConnections.get(String(signal.sender_id));
    if (!peer) {
      return;
    }
    if (!localStream) {
      pendingSignals.push(signal);
      return;
    }
    if (signal.type === "offer") {
      await peer.connection.setRemoteDescription(signal.payload);
      const answer = await peer.connection.createAnswer();
      await peer.connection.setLocalDescription(answer);
      await waitForIceGathering(peer.connection);
      await sendDescription(signal.sender_id, "answer", peer.connection.localDescription);
    } else if (signal.type === "answer" && peer.connection.signalingState === "have-local-offer") {
      await peer.connection.setRemoteDescription(signal.payload);
    }
  }

  async function syncMeeting() {
    if (syncing || hasEnded) {
      return;
    }
    syncing = true;
    try {
      const state = await sendRequest({ action: "sync", after_id: lastSignalId });
      const activeParticipants = new Set();
      for (const participant of state.participants) {
        const key = String(participant.user_id);
        activeParticipants.add(key);
        participantElement(participant);
        const peer = createPeer(participant);
        if (localStream && userId < participant.user_id) {
          await initiateOffer(participant);
        }
      }

      for (const [userKey] of peerConnections) {
        if (!activeParticipants.has(userKey)) {
          removeParticipant(userKey);
        }
      }
      for (const userKey of participantItems.keys()) {
        if (!activeParticipants.has(userKey)) {
          removeParticipant(userKey);
        }
      }
      emptyParticipants.hidden = activeParticipants.size > 0;
      participantCount.textContent = String(activeParticipants.size + 1);

      const signalsToHandle = pendingSignals.concat(state.signals);
      pendingSignals = [];
      for (const signal of signalsToHandle) {
        try {
          await handleSignal(signal);
        } catch (error) {
          showFeedback(`Koneksi peserta gagal diproses: ${error.message}`, "error");
        }
      }
      lastSignalId = Math.max(lastSignalId, state.after_id);
      showFeedback(
        activeParticipants.size
          ? `${activeParticipants.size + 1} peserta berada di ruang meeting.`
          : "Ruang siap. Bagikan kode meeting untuk mengundang peserta."
      );
    } catch (error) {
      showFeedback(error.message, "error");
      if (hasEnded) {
        window.setTimeout(() => window.location.assign("dashboard.php?page=meetings"), 1800);
      }
    } finally {
      syncing = false;
    }
  }

  async function enableAINoise() {
    if (aiNoiseEnabled && aiOutputStream) return;
    if (!window.DeepFilterNoiseProcessor) {
      throw new Error("Pemroses AI Noise belum dimuat.");
    }

    aiNoiseProcessor = aiNoiseProcessor ?? new window.DeepFilterNoiseProcessor();
    showFeedback("Memuat model DeepFilterNet AI... sekali pada awal meeting.");
    await aiNoiseProcessor.load();
    aiAudioContext = aiAudioContext ?? new AudioContext({ sampleRate: 48000 });
    await aiAudioContext.resume();

    const source = aiAudioContext.createMediaStreamSource(rawLocalStream ?? localStream);
    aiProcessorNode = aiAudioContext.createScriptProcessor(512, 1, 1);
    const destination = aiAudioContext.createMediaStreamDestination();
    const ring = new Float32Array(1920);
    let ringLength = 0;
    let outputQueue = [];

    aiProcessorNode.onaudioprocess = (event) => {
      const input = event.inputBuffer.getChannelData(0);
      const output = event.outputBuffer.getChannelData(0);

      ring.set(input, ringLength);
      ringLength += input.length;

      if (ringLength >= 960) {
        const frame = new Float32Array(ring.subarray(0, 960));
        ring.copyWithin(0, 480);
        ringLength -= 480;
        void aiNoiseProcessor.processFrame(frame).then((processed) => {
          outputQueue = outputQueue.concat(Array.from(processed.subarray(480)));
        }).catch(() => {
          outputQueue = outputQueue.concat(Array.from(frame.subarray(480)));
        });
      }

      for (let i = 0; i < output.length; i++) {
        const value = outputQueue.length ? outputQueue.shift() : 0;
        output[i] = micMuted ? 0 : value;
      }
    };

    source.connect(aiProcessorNode);
    aiProcessorNode.connect(destination);
    aiOutputStream = new MediaStream([
      destination.stream.getAudioTracks()[0],
      ...localStream.getVideoTracks(),
    ]);
  }

  function disableAINoise() {
    aiProcessorNode?.disconnect();
    aiProcessorNode = null;
    aiOutputStream = null;
  }

  async function startMedia() {
    if (!navigator.mediaDevices?.getUserMedia) {
      showFeedback("Browser ini tidak mendukung akses kamera dan mikrofon.", "error");
      return;
    }
    startButton.disabled = true;
    showFeedback("Meminta izin kamera dan mikrofon...");
    try {
      const preferredConstraints = {
        audio: {
          ...(mediaSettings.microphoneId ? { deviceId: { exact: mediaSettings.microphoneId } } : {}),
          noiseSuppression: noiseReduction,
          echoCancellation: true,
          autoGainControl: true,
        },
        video: mediaSettings.cameraId ? { deviceId: { exact: mediaSettings.cameraId } } : true,
      };
      try {
        localStream = await navigator.mediaDevices.getUserMedia(preferredConstraints);
      } catch (error) {
        if (error.name !== "OverconstrainedError" && error.name !== "NotFoundError") {
          throw error;
        }
        localStream = await navigator.mediaDevices.getUserMedia({
            audio: {
              noiseSuppression: noiseReduction,
              echoCancellation: true,
              autoGainControl: true,
            },
          video: true,
        });
      }
      for (const track of localStream.getAudioTracks()) {
        track.enabled = !micMuted;
      }
      rawLocalStream = rawLocalStream ?? localStream;
      for (const track of localStream.getVideoTracks()) {
        track.enabled = cameraEnabled;
      }
      if (aiNoiseEnabled) {
        try {
          await enableAINoise();
          if (aiOutputStream) {
            localStream = aiOutputStream;
            aiNoiseProcessor.setEnabled(true);
          }
        } catch (error) {
          aiNoiseEnabled = false;
          showFeedback(error.message, "error");
        }
      }
      localVideo.srcObject = localStream;
      localPlaceholder.hidden = cameraEnabled;
      for (const peer of peerConnections.values()) {
        localStream.getTracks().forEach((track) => peer.connection.addTrack(track, localStream));
      }
      setMediaControlsEnabled(true);
      startButton.textContent = "Perangkat aktif";
      startButton.classList.add("is-started");
      updateMediaButtons();
      showFeedback("Perangkat siap. Menyambungkan peserta...");
      await syncMeeting();
    } catch (error) {
      startButton.disabled = false;
      const reason = error.name === "NotAllowedError"
        ? "Izin kamera/mikrofon ditolak. Izinkan akses dari pengaturan situs browser."
        : error.name === "NotFoundError" || error.name === "OverconstrainedError"
          ? "Perangkat pilihan tidak ditemukan. Periksa pilihan kamera/mikrofon di menu Perangkat."
        : "Kamera atau mikrofon tidak dapat digunakan. Pastikan perangkat tersedia dan tidak dipakai aplikasi lain.";
      showFeedback(reason, "error");
    }
  }

  startButton.addEventListener("click", startMedia);

  micButton.addEventListener("click", () => {
    if (!localStream) return;
    micMuted = !micMuted;
    localStream.getAudioTracks().forEach((track) => {
      track.enabled = !micMuted;
    });
    updateMediaButtons();
  });

  cameraButton.addEventListener("click", () => {
    if (!localStream) return;
    cameraEnabled = !cameraEnabled;
    localStream.getVideoTracks().forEach((track) => {
      track.enabled = cameraEnabled;
    });
    localPlaceholder.hidden = cameraEnabled;
    updateMediaButtons();
  });

  noiseModeSelect.addEventListener("change", async () => {
    if (!localStream) return;
    const nextMode = noiseModeSelect.value === "ai" ? "ai" : "normal";
    if (nextMode === noiseMode) return;
    noiseModeSelect.disabled = true;
    aiNoiseEnabled = nextMode === "ai";
    noiseReduction = nextMode === "normal";
    try {
      if (nextMode === "ai") {
        await enableAINoise();
        if (aiOutputStream) {
          localStream = aiOutputStream;
          aiNoiseProcessor.setEnabled(true);
          for (const peer of peerConnections.values()) {
            localStream.getTracks().forEach((track) => peer.connection.addTrack(track, localStream));
          }
        }
      } else {
        aiNoiseProcessor?.setEnabled(false);
        disableAINoise();
        localStream = rawLocalStream;
        for (const track of localStream.getAudioTracks()) {
          await track.applyConstraints({
            noiseSuppression: true,
            echoCancellation: true,
            autoGainControl: true,
          });
        }
      }
      noiseMode = nextMode;
      noiseReduction = nextMode === "normal";
      aiNoiseEnabled = nextMode === "ai";
      mediaSettings.noiseMode = noiseMode;
      mediaSettings.noiseReduction = noiseReduction;
      mediaSettings.aiNoiseEnabled = aiNoiseEnabled;
      sessionStorage.setItem(`edustream-meeting-device:${roomCode}`, JSON.stringify(mediaSettings));
      updateMediaButtons();
      showFeedback(noiseMode === "ai"
        ? "AI Noise DeepFilterNet aktif."
        : "Pengurangan suara bising Normal aktif.");
    } catch (error) {
      noiseModeSelect.value = noiseMode;
      updateMediaButtons();
      showFeedback(error.message, "error");
    } finally {
      noiseModeSelect.disabled = false;
    }
  });

  document.querySelectorAll("[data-copy-invite]").forEach((button) => {
    button.addEventListener("click", async () => {
      try {
        await navigator.clipboard.writeText(roomCode);
        button.textContent = "Kode tersalin";
      } catch {
        showFeedback(`Kode meeting: ${roomCode}. Salin kode secara manual.`, "error");
      }
    });
  });

  document.querySelector("[data-leave-meeting]").addEventListener("click", async () => {
    if (isHost && !window.confirm("Akhiri meeting untuk semua peserta?")) {
      return;
    }
    try {
      await sendRequest({ action: "leave", end_meeting: isHost });
      hasEnded = true;
      localStream?.getTracks().forEach((track) => track.stop());
      peerConnections.forEach((peer) => peer.connection.close());
      window.location.assign("dashboard.php?page=meetings");
    } catch (error) {
      showFeedback(error.message, "error");
    }
  });

  setMediaControlsEnabled(false);
  updateMediaButtons();
  syncMeeting();
  window.setInterval(syncMeeting, 1800);
  const urlSettings = new URLSearchParams(window.location.search);
  const hasSavedDeviceSettings = typeof mediaSettings.cameraEnabled === "boolean"
    || typeof mediaSettings.micMuted === "boolean"
    || Boolean(mediaSettings.cameraId || mediaSettings.microphoneId || mediaSettings.speakerId);
  if (urlSettings.get("start") === "1" || hasSavedDeviceSettings) {
    startMedia();
  }
}
