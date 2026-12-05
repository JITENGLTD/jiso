/**
 * The media of a message, a status or a post.
 *
 * The files live outside the web root, so the browser asks the server for
 * them and shows them from a local object URL. The answer is kept, so a
 * picture is fetched only once.
 */
import { getTokens } from './api.js';

const cache = new Map();

/**
 * The address of a media file.
 *
 * @param {number|string} mediaId
 * @returns {Promise<string>} the object URL of the file
 */
export function resolveMediaUrl(mediaId) {
  const key = String(mediaId);
  if (cache.has(key)) return cache.get(key);
  const tokens = getTokens() || {};
  const promise = fetch(new URL('/api/v1/media/' + encodeURIComponent(key) + '/file', location.origin).href, {
    headers: { Authorization: 'Bearer ' + (tokens.access_token || '') },
  }).then((response) => {
    if (!response.ok) throw new Error('media ' + response.status);
    return response.blob();
  }).then((blob) => URL.createObjectURL(blob));
  cache.set(key, promise);
  return promise;
}

/**
 * The kind of a media item, guessed from its mime type.
 *
 * @param {object} media
 * @returns {string} "image" | "video" | "audio" | "file"
 */
export function mediaKind(media) {
  const mime = String((media && media.mime_type) || '').toLowerCase();
  if (mime.startsWith('image/')) return 'image';
  if (mime.startsWith('video/')) return 'video';
  if (mime.startsWith('audio/')) return 'audio';
  const kind = String((media && media.kind) || '').toLowerCase();
  if (kind === 'image' || kind === 'video' || kind === 'audio' || kind === 'voice') return kind;
  return 'file';
}
