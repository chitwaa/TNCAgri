/**
 * FFMS Centralized API Service Layer
 * Base URL: http://localhost:8000/api
 */

const API_BASE = window.location.origin + '/api';

class ApiService {
  getToken() {
    return localStorage.getItem('ffms_jwt_token') || '';
  }

  setToken(token) {
    if (token) {
      localStorage.setItem('ffms_jwt_token', token);
    } else {
      localStorage.removeItem('ffms_jwt_token');
    }
  }

  getHeaders() {
    const headers = {
      'Content-Type': 'application/json',
      'Accept': 'application/json'
    };
    const token = this.getToken();
    if (token) {
      headers['Authorization'] = `Bearer ${token}`;
    }
    return headers;
  }

  async request(endpoint, options = {}) {
    const url = endpoint.startsWith('http') ? endpoint : `${API_BASE}${endpoint}`;
    const config = {
      ...options,
      headers: {
        ...this.getHeaders(),
        ...(options.headers || {})
      }
    };

    try {
      const res = await fetch(url, config);

      // Read response as text first so we can diagnose non-JSON responses
      const text = await res.text();

      // If response is empty
      if (!text || text.trim() === '') {
        const err = new Error('The server returned an empty response. Check that the PHP server is running.');
        err.code = 'EMPTY_RESPONSE';
        err.status = res.status;
        throw err;
      }

      // If response starts with HTML tags, PHP returned an error page
      if (text.trimStart().startsWith('<')) {
        // Try to extract a useful message from the PHP error HTML
        const match = text.match(/<b>([^<]+)<\/b>/) || text.match(/<title>([^<]+)<\/title>/);
        const hint = match ? match[1] : 'PHP server error';
        const err = new Error(`Server error: ${hint}. The PHP server may not be running or has a fatal error.`);
        err.code = 'SERVER_HTML_ERROR';
        err.status = res.status;
        err.raw = text.slice(0, 500);
        throw err;
      }

      // Parse as JSON
      let data;
      try {
        data = JSON.parse(text);
      } catch (parseErr) {
        const err = new Error(`Invalid JSON response from server: ${text.slice(0, 100)}`);
        err.code = 'INVALID_JSON';
        err.status = res.status;
        throw err;
      }

      if (!res.ok || data.success === false) {
        if (res.status === 401) {
          window.dispatchEvent(new CustomEvent('ffms_auth_expired'));
        }
        const errorMsg = data.error?.message || `Request failed with status ${res.status}`;
        const err = new Error(errorMsg);
        err.code = data.error?.code || 'API_ERROR';
        err.status = res.status;
        throw err;
      }

      return data.data;

    } catch (err) {
      // Only log if not already a handled API error
      if (!err.code) {
        console.error(`[API ${options.method || 'GET'} ${endpoint}] Unexpected error:`, err);
      } else {
        console.warn(`[API ${options.method || 'GET'} ${endpoint}] ${err.code}: ${err.message}`);
      }
      throw err;
    }
  }

  get(endpoint, params = {}) {
    const query = new URLSearchParams();
    Object.entries(params).forEach(([key, val]) => {
      if (val !== undefined && val !== null && val !== '') {
        query.append(key, val);
      }
    });
    const queryString = query.toString();
    const url = queryString ? `${endpoint}?${queryString}` : endpoint;
    return this.request(url, { method: 'GET' });
  }

  post(endpoint, body = {}) {
    return this.request(endpoint, {
      method: 'POST',
      body: JSON.stringify(body)
    });
  }

  put(endpoint, body = {}) {
    return this.request(endpoint, {
      method: 'PUT',
      body: JSON.stringify(body)
    });
  }

  delete(endpoint) {
    return this.request(endpoint, { method: 'DELETE' });
  }
}

export const api = new ApiService();
export default api;
