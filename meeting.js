const room = document.querySelector(".meeting-room-body");
const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? "";

if (room) {
  const roomCode = room.dataset.roomCode;
  const userId = Number(room.dataset.userId);
  const isHost = room.dataset.isHost === "1";
  const isGuest = room.dataset.isGuest === "1";
  const guestLinkToken = room.dataset.guestToken ?? "";
  const videoGrid = document.querySelector("#meeting-video-grid");
  const localVideo = document.querySelector("[data-local-video]");
  const localPlaceholder = document.querySelector("[data-local-placeholder]");
  const localMicState = document.querySelector("[data-local-mic-state]");
  const feedback = document.querySelector("[data-room-feedback]");
  const startButton = document.querySelector("[data-start-media]");
  const micButton = document.querySelector("[data-toggle-mic]");
  const cameraButton = document.querySelector("[data-toggle-camera]");
  const screenShareButton = document.querySelector("[data-toggle-screen-share]");
  const drawingButton = document.querySelector("[data-toggle-drawing]");
  const clearDrawingButton = document.querySelector("[data-clear-drawing]");
  const whiteboard = document.querySelector("[data-whiteboard]");
  const whiteboardContext = whiteboard.getContext("2d");
  const drawingCursors = document.querySelector("[data-drawing-cursors]");
  const localDrawingCursor = document.createElement("span");
  localDrawingCursor.className = "meeting-drawing-cursor is-local";
  const localDrawingCursorLabel = document.createElement("span");
  localDrawingCursorLabel.className = "meeting-drawing-cursor-label";
  localDrawingCursorLabel.textContent = "Kamu";
  localDrawingCursor.append(localDrawingCursorLabel);
  localDrawingCursor.hidden = true;
  drawingCursors.append(localDrawingCursor);
  const noiseModeSelect = document.querySelector("[data-noise-mode]");
  const participantList = document.querySelector("[data-participant-list]");
  const participantCount = document.querySelector("[data-participant-count]");
  const guestLobby = document.querySelector("[data-guest-lobby]");
  const guestLobbyList = document.querySelector("[data-guest-lobby-list]");
  const guestLobbyEmpty = document.querySelector("[data-guest-lobby-empty]");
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
  let screenStream = null;
  let drawingEnabled = false;
  let activeStrokeId = null;
  let lastCursorSentAt = 0;
  let drawingStrokes = [];
  const strokesById = new Map();
  const remoteCursors = new Map();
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
    screenShareButton.disabled = !enabled;
    drawingButton.disabled = !enabled;
    clearDrawingButton.disabled = !enabled;
    noiseModeSelect.disabled = !enabled;
  }

  function updateMediaButtons() {
    screenShareButton.disabled = !localStream;
    micButton.setAttribute("aria-pressed", String(!micMuted));
    micButton.querySelector("[data-mic-icon]").src = micMuted ? "mic-off.png?v=transparent-1" : "mic-on.png?v=transparent-1";
    micButton.querySelector("span").textContent = micMuted ? "Aktifkan mic" : "Bisukan mic";
    cameraButton.setAttribute("aria-pressed", String(cameraEnabled));
    cameraButton.querySelector("[data-camera-icon]").src = cameraEnabled ? "camera-on.png?v=transparent-1" : "camera-off.png?v=transparent-1";
    cameraButton.querySelector("span").textContent = cameraEnabled ? "Matikan kamera" : "Nyalakan kamera";
    noiseModeSelect.value = noiseMode;
    localMicState.src = micMuted ? "mic-off.png?v=transparent-1" : "mic-on.png?v=transparent-1";
    localMicState.hidden = false;
    localMicState.setAttribute("aria-label", micMuted ? "Mikrofon dibisukan" : "Mikrofon aktif");
    screenShareButton.setAttribute("aria-pressed", String(Boolean(screenStream)));
    screenShareButton.querySelector("span:last-child").textContent = screenStream
      ? "Berhenti berbagi"
      : "Bagikan layar";
    drawingButton.setAttribute("aria-pressed", String(drawingEnabled));
    drawingButton.querySelector("span:last-child").textContent = drawingEnabled
      ? "Selesai menggambar"
      : "Mulai menggambar";
    videoGrid.classList.toggle("is-drawing", drawingEnabled);
  }

  function outgoingTrack(kind) {
    if (kind === "video") {
      return screenStream?.getVideoTracks()[0] ?? localStream?.getVideoTracks()[0] ?? null;
    }
    return localStream?.getAudioTracks()[0] ?? null;
  }

  async function syncPeerTracks(peer) {
    for (const kind of ["audio", "video"]) {
      const track = outgoingTrack(kind);
      let sender = peer.senders.get(kind)
        ?? peer.connection.getSenders().find((item) => item.track?.kind === kind);

      if (!sender && track) {
        sender = peer.connection.addTrack(track, peer.localOutgoingStream);
      }
      if (sender) {
        peer.senders.set(kind, sender);
        if (sender.track !== track) {
          await sender.replaceTrack(track);
        }
      }
    }
  }

  function sendPeerMessage(peer, message) {
    const channel = message.type === "draw-cursor"
      ? peer.cursorChannel
      : peer.dataChannel;
    const bufferLimit = message.type === "draw-cursor" ? 4096 : 128000;
    if (channel?.readyState === "open" && channel.bufferedAmount < bufferLimit) {
      try {
        channel.send(JSON.stringify(message));
      } catch (error) {
        showFeedback(`Data meeting ke ${peer.name} gagal dikirim: ${error.message}`, "error");
      }
    }
  }

  function broadcastPeerMessage(message) {
    for (const peer of peerConnections.values()) {
      sendPeerMessage(peer, message);
    }
  }

  function setRemoteCursor(peer, point, active) {
    let cursor = remoteCursors.get(peer);
    if (!active || !point) {
      cursor?.remove();
      remoteCursors.delete(peer);
      return;
    }

    if (!cursor) {
      cursor = document.createElement("span");
      cursor.className = "meeting-drawing-cursor";
      const label = document.createElement("span");
      label.className = "meeting-drawing-cursor-label";
      cursor.append(label);
      drawingCursors.append(cursor);
      remoteCursors.set(peer, cursor);
    }
    cursor.querySelector(".meeting-drawing-cursor-label").textContent = peer.name;
    cursor.style.left = `${point.x * 100}%`;
    cursor.style.top = `${point.y * 100}%`;
  }

  function setLocalCursor(point, active) {
    localDrawingCursor.hidden = !active || !point || !drawingEnabled;
    if (point) {
      localDrawingCursor.style.left = `${point.x * 100}%`;
      localDrawingCursor.style.top = `${point.y * 100}%`;
    }
  }

  function sendCursorPosition(point, active = true) {
    broadcastPeerMessage({ type: "draw-cursor", point, active });
  }

  function drawSegment(stroke, from, to) {
    const width = whiteboard.clientWidth;
    const height = whiteboard.clientHeight;
    if (!width || !height) return;
    whiteboardContext.beginPath();
    whiteboardContext.strokeStyle = stroke.color;
    whiteboardContext.lineWidth = 4;
    whiteboardContext.lineCap = "round";
    whiteboardContext.lineJoin = "round";
    whiteboardContext.moveTo(from.x * width, from.y * height);
    whiteboardContext.lineTo(to.x * width, to.y * height);
    whiteboardContext.stroke();
  }

  function redrawWhiteboard() {
    whiteboardContext.clearRect(0, 0, whiteboard.clientWidth, whiteboard.clientHeight);
    for (const stroke of drawingStrokes) {
      for (let index = 1; index < stroke.points.length; index += 1) {
        drawSegment(stroke, stroke.points[index - 1], stroke.points[index]);
      }
      if (stroke.points.length === 1) {
        drawSegment(stroke, stroke.points[0], stroke.points[0]);
      }
    }
  }

  function resizeWhiteboard() {
    const { width, height } = whiteboard.getBoundingClientRect();
    const pixelRatio = window.devicePixelRatio || 1;
    whiteboard.width = Math.max(1, Math.round(width * pixelRatio));
    whiteboard.height = Math.max(1, Math.round(height * pixelRatio));
    whiteboardContext.setTransform(pixelRatio, 0, 0, pixelRatio, 0, 0);
    redrawWhiteboard();
  }

  function normalizedPoint(point) {
    if (
      !point
      || typeof point.x !== "number"
      || typeof point.y !== "number"
      || !Number.isFinite(point.x)
      || !Number.isFinite(point.y)
    ) {
      return null;
    }
    return {
      x: Math.min(1, Math.max(0, point.x)),
      y: Math.min(1, Math.max(0, point.y)),
    };
  }

  function applyDrawingMessage(message) {
    if (message.type === "clear") {
      drawingStrokes = [];
      strokesById.clear();
      redrawWhiteboard();
      return;
    }

    if (message.type === "draw-start") {
      const point = normalizedPoint(message.point);
      if (typeof message.id !== "string" || !point) return;
      if (drawingStrokes.length >= 1000) {
        const oldestStroke = drawingStrokes.shift();
        strokesById.delete(oldestStroke.id);
        redrawWhiteboard();
      }
      const stroke = { id: message.id, color: "#ffec70", points: [point] };
      drawingStrokes.push(stroke);
      strokesById.set(stroke.id, stroke);
      drawSegment(stroke, point, point);
      return;
    }

    if (message.type === "draw-point") {
      const point = normalizedPoint(message.point);
      const stroke = typeof message.id === "string" ? strokesById.get(message.id) : null;
      if (!stroke || !point || stroke.points.length >= 2000) return;
      const previous = stroke.points[stroke.points.length - 1];
      stroke.points.push(point);
      drawSegment(stroke, previous, point);
      return;
    }

    if (message.type === "draw-end" && typeof message.id === "string") {
      strokesById.delete(message.id);
      return;
    }

    if (message.type === "screen-share") {
      const peer = peerConnections.get(String(message.senderId));
      peer?.tile.classList.toggle("is-screen-share", message.active === true);
    }
  }

  function configureDataChannel(peer, channel) {
    if (channel.label === "meeting-whiteboard") {
      peer.dataChannel = channel;
    } else if (channel.label === "meeting-cursors") {
      peer.cursorChannel = channel;
    } else {
      channel.close();
      return;
    }

    channel.addEventListener("open", () => {
      if (channel.label === "meeting-whiteboard") {
        sendPeerMessage(peer, { type: "screen-share", active: Boolean(screenStream), senderId: userId });
      }
    });
    channel.addEventListener("close", () => {
      if (channel.label === "meeting-cursors") {
        setRemoteCursor(peer, null, false);
      }
    });
    channel.addEventListener("message", (event) => {
      if (typeof event.data !== "string" || event.data.length > 2048) return;
      try {
        const message = JSON.parse(event.data);
        if (channel.label === "meeting-cursors" && message.type === "draw-cursor") {
          setRemoteCursor(peer, normalizedPoint(message.point), message.active === true);
        } else if (channel.label === "meeting-whiteboard" && message.type === "screen-share") {
          peer.tile.classList.toggle("is-screen-share", message.active === true);
        } else if (channel.label === "meeting-whiteboard") {
          applyDrawingMessage(message);
        }
      } catch {
        showFeedback("Data papan gambar dari peserta tidak dapat dibaca.", "error");
      }
    });
  }

  function whiteboardPoint(event) {
    const bounds = whiteboard.getBoundingClientRect();
    return {
      x: Math.min(1, Math.max(0, (event.clientX - bounds.left) / bounds.width)),
      y: Math.min(1, Math.max(0, (event.clientY - bounds.top) / bounds.height)),
    };
  }

  whiteboard.addEventListener("pointerdown", (event) => {
    if (!drawingEnabled || event.button !== 0) return;
    const point = whiteboardPoint(event);
    sendCursorPosition(point);
    setLocalCursor(point, true);
    const strokeId = `${userId}-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    activeStrokeId = strokeId;
    applyDrawingMessage({ type: "draw-start", id: strokeId, point });
    broadcastPeerMessage({ type: "draw-start", id: strokeId, point });
    whiteboard.setPointerCapture(event.pointerId);
  });

  whiteboard.addEventListener("pointermove", (event) => {
    if (!drawingEnabled) return;
    const point = whiteboardPoint(event);
    setLocalCursor(point, true);
    const now = performance.now();
    if (now - lastCursorSentAt >= 40) {
      sendCursorPosition(point);
      lastCursorSentAt = now;
    }
    if (activeStrokeId) {
      const message = { type: "draw-point", id: activeStrokeId, point };
      applyDrawingMessage(message);
      broadcastPeerMessage(message);
    }
  });

  function finishDrawingStroke() {
    if (activeStrokeId) {
      const message = { type: "draw-end", id: activeStrokeId };
      applyDrawingMessage(message);
      broadcastPeerMessage(message);
    }
    activeStrokeId = null;
    setLocalCursor(null, false);
    sendCursorPosition(null, false);
  }

  whiteboard.addEventListener("pointerup", finishDrawingStroke);
  whiteboard.addEventListener("pointercancel", finishDrawingStroke);
  whiteboard.addEventListener("pointerleave", () => {
    if (!activeStrokeId) {
      setLocalCursor(null, false);
      sendCursorPosition(null, false);
    }
  });
  window.addEventListener("resize", resizeWhiteboard);
  resizeWhiteboard();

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
      setRemoteCursor(peer, null, false);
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
    videoGrid.insertBefore(tile, whiteboard);

    const peer = {
      connection,
      tile,
      video,
      name: participant.name,
      offerSent: false,
      dataChannel: null,
      cursorChannel: null,
      localDescriptionSent: false,
      pendingLocalCandidates: [],
      pendingRemoteCandidates: [],
      senders: new Map(),
      localOutgoingStream: new MediaStream(),
    };
    peerConnections.set(userKey, peer);

    connection.addEventListener("icecandidate", (event) => {
      if (!event.candidate) {
        return;
      }
      const candidate = event.candidate.toJSON();
      if (!peer.localDescriptionSent) {
        peer.pendingLocalCandidates.push(candidate);
        return;
      }
      void sendCandidate(participant.user_id, candidate).catch((error) => {
        showFeedback(`Kandidat koneksi ke ${peer.name} gagal dikirim: ${error.message}`, "error");
      });
    });
    connection.addEventListener("track", (event) => {
      if (event.streams[0]) {
        video.srcObject = event.streams[0];
        placeholder.hidden = true;
      }
    });
    connection.addEventListener("datachannel", (event) => {
      configureDataChannel(peer, event.channel);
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

  async function sendCandidate(participantId, candidate) {
    await sendRequest({
      action: "signal",
      recipient_id: participantId,
      signal_type: "candidate",
      payload: candidate,
    });
  }

  async function sendPendingCandidates(peer, participantId) {
    peer.localDescriptionSent = true;
    for (const candidate of peer.pendingLocalCandidates.splice(0)) {
      await sendCandidate(participantId, candidate);
    }
  }

  async function addRemoteCandidate(peer, candidate) {
    if (!peer.connection.remoteDescription) {
      peer.pendingRemoteCandidates.push(candidate);
      return;
    }
    await peer.connection.addIceCandidate(candidate);
  }

  async function addPendingRemoteCandidates(peer) {
    for (const candidate of peer.pendingRemoteCandidates.splice(0)) {
      await peer.connection.addIceCandidate(candidate);
    }
  }

  async function initiateOffer(participant) {
    const peer = createPeer(participant);
    if (peer.offerSent || peer.connection.signalingState !== "stable") {
      return;
    }
    peer.offerSent = true;
    try {
      if (!peer.dataChannel) {
        configureDataChannel(peer, peer.connection.createDataChannel("meeting-whiteboard"));
      }
      if (!peer.cursorChannel) {
        configureDataChannel(peer, peer.connection.createDataChannel("meeting-cursors", {
          ordered: false,
          maxRetransmits: 0,
        }));
      }
      await syncPeerTracks(peer);
      const offer = await peer.connection.createOffer();
      await peer.connection.setLocalDescription(offer);
      await sendDescription(participant.user_id, "offer", peer.connection.localDescription);
      await sendPendingCandidates(peer, participant.user_id);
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
    if (signal.type === "candidate") {
      await addRemoteCandidate(peer, signal.payload);
    } else if (signal.type === "offer") {
      await peer.connection.setRemoteDescription(signal.payload);
      await addPendingRemoteCandidates(peer);
      const answer = await peer.connection.createAnswer();
      await peer.connection.setLocalDescription(answer);
      await sendDescription(signal.sender_id, "answer", peer.connection.localDescription);
      await sendPendingCandidates(peer, signal.sender_id);
    } else if (signal.type === "answer" && peer.connection.signalingState === "have-local-offer") {
      await peer.connection.setRemoteDescription(signal.payload);
      await addPendingRemoteCandidates(peer);
    }
  }

  async function syncMeeting() {
    if (syncing || hasEnded) {
      return;
    }
    syncing = true;
    try {
      const state = await sendRequest({ action: "sync", after_id: lastSignalId });
      if (isHost && guestLobby) {
        await refreshGuestLobby();
      }
      const activeParticipants = new Set();
      for (const participant of state.participants) {
        const key = String(participant.user_id);
        activeParticipants.add(key);
        participantElement(participant);
        const peer = createPeer(participant);
        if (localStream) {
          await syncPeerTracks(peer);
        }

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
      videoGrid.classList.toggle("is-solo", activeParticipants.size === 0);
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
        window.setTimeout(() => window.location.assign(
          isGuest ? "guest-meeting.php?ended=1" : "dashboard.php?page=meetings"
        ), 1800);
      }
    } finally {
      syncing = false;
    }
  }

  async function refreshGuestLobby() {
    const state = await sendRequest({ action: "guest_lobby" });
    guestLobbyList.replaceChildren();
    for (const guest of state.pending_guests) {
      const row = document.createElement("div");
      row.className = "meeting-guest-request";
      const name = document.createElement("span");
      name.textContent = guest.name;
      const approve = document.createElement("button");
      approve.type = "button";
      approve.textContent = "Izinkan";
      approve.addEventListener("click", async () => {
        approve.disabled = true;
        try {
          await sendRequest({ action: "guest_admit", guest_id: guest.user_id, decision: "approve" });
          await refreshGuestLobby();
        } catch (error) {
          approve.disabled = false;
          showFeedback(error.message, "error");
        }
      });
      const deny = document.createElement("button");
      deny.type = "button";
      deny.textContent = "Tolak";
      deny.addEventListener("click", async () => {
        deny.disabled = true;
        try {
          await sendRequest({ action: "guest_admit", guest_id: guest.user_id, decision: "deny" });
          await refreshGuestLobby();
        } catch (error) {
          deny.disabled = false;
          showFeedback(error.message, "error");
        }
      });
      row.append(name, approve, deny);
      guestLobbyList.append(row);
    }
    guestLobbyEmpty.hidden = state.pending_guests.length > 0;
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
      await Promise.all([...peerConnections.values()].map(syncPeerTracks));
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
    localPlaceholder.hidden = Boolean(screenStream) || cameraEnabled;
    updateMediaButtons();
  });

  async function stopScreenShare(stream = screenStream) {
    if (!stream || screenStream !== stream) return;
    screenStream = null;
    stream.getTracks().forEach((track) => track.stop());
    localVideo.srcObject = localStream;
    localPlaceholder.hidden = cameraEnabled;
    localVideo.closest(".meeting-video-tile").classList.remove("is-screen-share");
    updateMediaButtons();
    broadcastPeerMessage({ type: "screen-share", active: false, senderId: userId });
    await Promise.all([...peerConnections.values()].map(syncPeerTracks));
    showFeedback("Berbagi layar dihentikan.");
  }

  screenShareButton.addEventListener("click", async () => {
    if (screenStream) {
      try {
        await stopScreenShare();
      } catch (error) {
        showFeedback(`Tidak dapat menghentikan berbagi layar: ${error.message}`, "error");
      }
      return;
    }

    if (!navigator.mediaDevices?.getDisplayMedia) {
      showFeedback("Browser ini belum mendukung berbagi layar. Coba browser versi terbaru.", "error");
      return;
    }

    screenShareButton.disabled = true;
    let requestedStream = null;
    try {
      const stream = await navigator.mediaDevices.getDisplayMedia({
        video: { frameRate: { ideal: 15, max: 30 } },
        audio: false,
      });
      requestedStream = stream;
      if (!stream.getVideoTracks().length) {
        stream.getTracks().forEach((track) => track.stop());
        throw new Error("Sumber layar tidak menyediakan video.");
      }
      screenStream = stream;
      stream.getVideoTracks()[0].addEventListener("ended", () => {
        void stopScreenShare(stream).catch((error) => {
          showFeedback(`Berbagi layar terhenti: ${error.message}`, "error");
        });
      }, { once: true });
      localVideo.srcObject = stream;
      localPlaceholder.hidden = true;
      localVideo.closest(".meeting-video-tile").classList.add("is-screen-share");
      await Promise.all([...peerConnections.values()].map(syncPeerTracks));
      broadcastPeerMessage({ type: "screen-share", active: true, senderId: userId });
      updateMediaButtons();
      showFeedback("Layar sedang dibagikan kepada peserta meeting.");
    } catch (error) {
      let cleanupError = null;
      if (screenStream === requestedStream) {
        screenStream = null;
        localVideo.srcObject = localStream;
        localPlaceholder.hidden = cameraEnabled;
        localVideo.closest(".meeting-video-tile").classList.remove("is-screen-share");
        updateMediaButtons();
        try {
          await Promise.all([...peerConnections.values()].map(syncPeerTracks));
        } catch (restoreError) {
          cleanupError = restoreError;
        }
      }
      if (requestedStream) {
        requestedStream.getTracks().forEach((track) => track.stop());
      }
      screenShareButton.disabled = false;
      const reason = error.name === "NotAllowedError"
        ? "Izin berbagi layar dibatalkan atau ditolak."
        : `Tidak dapat membagikan layar: ${error.message}`;
      showFeedback(
        cleanupError
          ? `${reason} Kamera peserta belum pulih: ${cleanupError.message}`
          : reason,
        "error"
      );
    }
  });

  drawingButton.addEventListener("click", () => {
    drawingEnabled = !drawingEnabled;
    if (!drawingEnabled) {
      setLocalCursor(null, false);
      sendCursorPosition(null, false);
    }
    updateMediaButtons();
    showFeedback(drawingEnabled
      ? "Mode menggambar aktif. Coretkan pointer pada area video untuk berbagi gambar."
      : "Mode menggambar dinonaktifkan.");
  });

  clearDrawingButton.addEventListener("click", () => {
    applyDrawingMessage({ type: "clear" });
    broadcastPeerMessage({ type: "clear" });
    showFeedback("Gambar papan meeting dihapus untuk semua peserta.");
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
          await Promise.all([...peerConnections.values()].map(syncPeerTracks));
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
      await Promise.all([...peerConnections.values()].map(syncPeerTracks));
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

  document.querySelectorAll("[data-copy-guest-link]").forEach((button) => {
    button.addEventListener("click", async () => {
      const inviteUrl = new URL(`guest-meeting.php?token=${encodeURIComponent(guestLinkToken)}`, window.location.href).href;
      try {
        await navigator.clipboard.writeText(inviteUrl);
        button.textContent = "Tautan tersalin";
      } catch (error) {
        showFeedback(`Tautan undangan tidak dapat disalin: ${error.message}`, "error");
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
      await stopScreenShare().catch((error) => {
        showFeedback(`Berbagi layar terhenti dengan kendala: ${error.message}`, "error");
      });
      localStream?.getTracks().forEach((track) => track.stop());
      peerConnections.forEach((peer) => peer.connection.close());
      window.location.assign(isGuest ? "guest-meeting.php?left=1" : "dashboard.php?page=meetings");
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
