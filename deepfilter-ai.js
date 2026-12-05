(function () {
  const MODEL_URL = "deepfilter.onnx";
  const AUX_URL = "deepfilter-auxiliary.bin";

  class DeepFilterNoiseProcessor {
    constructor() {
      this.session = null;
      this.erbForward = null;
      this.window = null;
      this.loading = null;
      this.enabled = true;
    }

    async load() {
      if (this.session) return;
      if (this.loading) return this.loading;
      this.loading = (async () => {
        if (!window.ort) throw new Error("ONNX Runtime belum dimuat.");
        const [session, auxResponse] = await Promise.all([
          window.ort.InferenceSession.create(MODEL_URL, { executionProviders: ["wasm"] }),
          fetch(AUX_URL),
        ]);
        if (!auxResponse.ok) throw new Error("Data DSP DeepFilterNet tidak dapat dimuat.");
        const buffer = await auxResponse.arrayBuffer();
        const values = new Float32Array(buffer);
        const erbSize = 481 * 32;
        this.erbForward = values.subarray(0, erbSize);
        this.window = values.subarray(erbSize + 32 * 481, erbSize + 32 * 481 + 960);
        this.session = session;
      })();
      return this.loading;
    }

    setEnabled(enabled) {
      this.enabled = enabled;
    }

    async processFrame(samples) {
      if (!this.enabled) return samples;
      await this.load();
      if (!this.session || !this.erbForward || !this.window) return samples;

      const real = new Float32Array(481);
      const imag = new Float32Array(481);

      for (let bin = 0; bin < 481; bin++) {
        let re = 0;
        let im = 0;
        const angleStep = (-2 * Math.PI * bin) / 960;
        for (let n = 0; n < 960; n++) {
          const windowed = samples[n] * this.window[n];
          const angle = angleStep * n;
          re += windowed * Math.cos(angle);
          im += windowed * Math.sin(angle);
        }
        real[bin] = re;
        imag[bin] = im;
      }

      const erb = new Float32Array(32);
      for (let band = 0; band < 32; band++) {
        let power = 0;
        for (let bin = 0; bin < 481; bin++) {
          const index = bin * 32 + band;
          power += this.erbForward[index] * (real[bin] * real[bin] + imag[bin] * imag[bin]);
        }
        erb[band] = (10 * Math.log10(Math.max(power, 1e-12))) * 0.1;
      }

      const spec = new Float32Array(192);
      for (let bin = 0; bin < 96; bin++) {
        spec[bin] = real[bin] / 960;
        spec[96 + bin] = imag[bin] / 960;
      }

      const feeds = {};
      feeds.feat_erb = new window.ort.Tensor("float32", erb, [1, 1, 1, 32]);
      feeds.feat_spec = new window.ort.Tensor("float32", spec, [1, 2, 1, 96]);
      const result = await this.session.run(feeds);
      const mask = result.erb_mask?.data;

      if (mask) {
        for (let bin = 0; bin < 481; bin++) {
          let bandGain = 1;
          let strongest = -1;
          let strongestWeight = 0;
          for (let band = 0; band < 32; band++) {
            const weight = this.erbForward[bin * 32 + band];
            if (weight > strongestWeight) {
              strongestWeight = weight;
              strongest = band;
            }
          }
          if (strongest >= 0) {
            bandGain = Math.max(0.05, Math.min(1, mask[strongest]));
          }
          real[bin] *= bandGain;
          imag[bin] *= bandGain;
        }
      }

      const output = new Float32Array(960);
      for (let n = 0; n < 960; n++) {
        let value = 0;
        const angleStep = (2 * Math.PI * n) / 960;
        for (let bin = 0; bin < 481; bin++) {
          value += real[bin] * Math.cos(angleStep * bin) - imag[bin] * Math.sin(angleStep * bin);
        }
        value /= 960;
        output[n] = Math.max(-1, Math.min(1, value * this.window[n]));
      }
      return output;
    }
  }

  window.DeepFilterNoiseProcessor = DeepFilterNoiseProcessor;
})();
