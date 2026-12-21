/**
 * @file
 * Media Drop upload interface with Dropzone.
 */

(function ($, Drupal, drupalSettings, once) {
  "use strict";

  // Store upload file data globally per instance
  const uploadFileData = {};

  Drupal.behaviors.mediaDropUpload = {
    attach: function (context, settings) {
      const config = drupalSettings.media_drop || {};
      // Drupal 10 correct use of once()
      const container = once(
        "media-drop-init",
        "#media-drop-upload-container",
        context
      );

      if (container.length === 0) {
        return;
      }

      const $container = $(container[0]);

      // Use user name from config, or localStorage for anonymous users
      let userName =
        config.user_name || localStorage.getItem("media_drop_user_name") || "";

      // Initialize the interface
      this.initInterface($container, config, userName);

      // Initialize Dropzone if the user has permission
      if (config.can_upload) {
        this.initDropzone($container, config);
      }

      // Load existing media if the user has permission
      if (config.can_view) {
        this.loadUserMedia(config);
      }
      // Load existing folders if the user has permission
      if (config.can_create_folder) {
        this.loadUserFolders(config, userName);
      }
    },

    initInterface: function ($container, config, userName) {
      const self = this;

      // Pre-fill user name if available
      if (config.user_name) {
        $("#user-name-input", $container).val(config.user_name);
      }

      // Gérer localStorage pour anonymes
      if (config.is_anonymous) {
        const savedName = localStorage.getItem("media_drop_user_name") || "";
        if (savedName) {
          $("#user-name-input").val(savedName);
        }
      }

      // Folder creation management
      if (config.can_create_folder) {
        $("#create-folder", $container).on("click", function (e) {
          e.preventDefault();
          $("#new-folder-form", $container).show();
        });

        $("#cancel-folder", $container).on("click", function (e) {
          e.preventDefault();
          $("#new-folder-form", $container).hide();
          $("#new-folder-name", $container).val("");
        });

        $("#confirm-folder", $container).on("click", function (e) {
          e.preventDefault();
          self.createFolder(config, $container);
        });
      }
    },

    initDropzone: function ($container, config) {
      const self = this;

      Dropzone.autoDiscover = false;

      // Full Dropzone behaviour (animated previews, progress, retry/abort,
      // folder drops, clear-completed button) lives in the shared
      // media_album_av_common factory; only the depot-specific callbacks
      // (user name, folder, notifications) are defined here.
      const dropzone = Drupal.MediaUploadDropzone.createFullDropzone(
        "#media-dropzone",
        {
          url: config.upload_url,
          maxFileSize: config.max_file_size || 125,
          maxPhotoSize: config.max_photo_size || 50,
          maxVideoSize: config.max_video_size || 250,
          maxThumbnailFilesize: config.max_file_size || 50,
          acceptedFiles: config.accepted_files || "image/*,video/*",
          chunkSize: config.chunk_size,
          $rootContainer: $container,
          dropzoneContainerSelector: ".media-drop-dropzone",
          showClearButton: true,
          progressUrl: config.upload_progress_url || null,

          // Username is required before anything is sent.
          validateFile: function () {
            const userName = $("#user-name-input", $container).val().trim();
            return userName
              ? null
              : Drupal.t("Please enter your name before dropping files.");
          },

          duplicateData: function (file) {
            const preserveHierarchy = self.shouldPreserveHierarchy($container);
            return {
              filename: file.name,
              file_size: file.size,
              user_name: $("#user-name-input", $container).val().trim(),
              subfolder: $("#folder-select", $container).val(),
              preserve_hierarchy: preserveHierarchy ? 1 : 0,
              relative_path: preserveHierarchy ? self.getRelativePath(file) : "",
            };
          },

          onSending: function (file, xhr, formData, helpers) {
            const userName = $("#user-name-input", $container).val().trim();
            const folder = $("#folder-select", $container).val();
            if (!userName) {
              alert(Drupal.t("Please enter your name before dropping files."));
              this.removeFile(file);
              return false;
            }
            const preserveHierarchy = self.shouldPreserveHierarchy($container);
            const relativePath = preserveHierarchy ? self.getRelativePath(file) : "";
            formData.append("user_name", userName);
            formData.append("subfolder", folder);
            formData.append("preserve_hierarchy", preserveHierarchy ? "1" : "0");
            formData.append("relative_path", relativePath);
            formData.append(
              "compute_phash",
              $("#compute-phash", $container).is(":checked") ? "1" : "0"
            );
            // Keep the retry metadata store populated (shared helpers).
            const entry = helpers.fileData(file);
            entry.userName = userName;
            entry.subfolder = folder;
            entry.relativePath = relativePath;
            entry.dropzone = this;
            return true;
          },

          onQueueComplete: function () {
            // Reload the media list after ALL files are uploaded. The
            // batch notification email is sent server-side by
            // media_drop_entity_update() once the background worker has
            // enriched every media of the batch (loadUserMedia polls
            // until no pending/processing item remains).
            self.loadUserMedia(config);
          },

          onFolderCollected: function (files) {
            if (typeof Drupal.announce === "function") {
              Drupal.announce(
                Drupal.t("@count file(s) added from the folder.", {
                  "@count": files.length,
                })
              );
            }
          },
        }
      );

      // Store dropzone reference for easy access
      $container.data("dropzone", dropzone);
    },

    /**
     * Returns the relative folder path of a file, if any.
     */
    getRelativePath: function (file) {
      // Shared implementation (media_album_av_common/media_upload_dropzone);
      // the uploadFileData fallback stays depot-specific.
      var shared = Drupal.MediaUploadDropzone
        ? Drupal.MediaUploadDropzone.getRelativePath(file)
        : "";
      if (shared) {
        return shared;
      }
      var path =
        (uploadFileData[file.name] && uploadFileData[file.name].relativePath) ||
        "";
      return String(path).replace(/\\/g, "/").replace(/^\/+/, "");
    },

    /**
     * Returns whether the folder hierarchy must be preserved.
     */
    shouldPreserveHierarchy: function ($container) {
      return $("#preserve-hierarchy", $container).is(":checked");
    },

    /**
     * Allow dropping folders onto the Dropzone area.
     *
     * Plain file drops are left untouched so the existing behaviour is kept.
     * Folder recursion itself is shared (media_album_av_common).
     */
    initFolderDrop: function ($container, dropzone) {
      if (!dropzone.element || !Drupal.MediaUploadDropzone) {
        return;
      }
      Drupal.MediaUploadDropzone.bindFolderDrop(
        dropzone.element,
        dropzone,
        function (files) {
          if (typeof Drupal.announce === "function") {
            Drupal.announce(
              Drupal.t("@count file(s) added from the folder.", {
                "@count": files.length,
              })
            );
          }
        }
      );
    },

    /**
     * Recursively collects files from dropped directory entries.
     *
     * Delegates to the shared implementation; collected files carry both
     * _mediaUploadRelativePath and the legacy _mediaDropRelativePath.
     */
    collectFolderEntries: function (entries) {
      return Drupal.MediaUploadDropzone.collectFolderEntries(entries);
    },

    triggerNotification: function ($container, config) {
      const userName = $("#user-name-input", $container).val().trim();
      const folder = $("#folder-select", $container).val();

      $.ajax({
        url: config.trigger_notification_url,
        method: "POST",
        data: {
          user_name: userName,
          subfolder: folder,
        },
        success: function (response) {
          // Notification email has been sent after all uploads completed.
          console.log("Notification triggered");
        },
        error: function (xhr) {
          console.error("Error triggering notification");
        },
      });
    },

    createFolder: function (config, $container) {
      const userName = $("#user-name-input", $container).val().trim();
      const folderName = $("#new-folder-name", $container).val().trim();

      if (!userName) {
        alert(Drupal.t("Please save your name first."));
        return;
      }

      if (!folderName) {
        alert(Drupal.t("Please enter a folder name."));
        return;
      }

      $.ajax({
        url: config.create_folder_url,
        method: "POST",
        data: {
          user_name: userName,
          folder_name: folderName,
        },
        success: function (response) {
          if (response.success) {
            const $select = $("#folder-select", $container);
            $select.append(
              $("<option>", {
                value: response.safe_folder_name,
                text: folderName,
              })
            );
            $select.val(response.safe_folder_name);
            $("#new-folder-form", $container).hide();
            $("#new-folder-name", $container).val("");
            if (typeof Drupal.announce === "function") {
              Drupal.announce(Drupal.t("Folder created"));
            }
          }
        },
        error: function (xhr) {
          alert(Drupal.t("Error creating folder"));
        },
      });
    },

    loadUserMedia: function (config) {
      const self = this;
      $.ajax({
        url: config.list_media_url,
        method: "GET",
        success: function (response) {
          if (response.media) {
            const $gallery = $("#media-gallery");
            $gallery.empty();

            if (response.media.length === 0) {
              $gallery.html("<p>" + Drupal.t("No media dropped yet.") + "</p>");
              return;
            }

            response.media.forEach(function (media) {
              const $item = $("<div>", { class: "media-item" });

              if (media.thumbnail) {
                $item.append(
                  $("<img>", { src: media.thumbnail, alt: media.name })
                );
              }

              $item.append(
                $("<div>", { class: "media-name", text: media.name })
              );

              if (media.subfolder) {
                $item.append(
                  $("<div>", { class: "media-folder", text: media.subfolder })
                );
              }

              // Deferred-processing status (thumbnail absent until ready).
              const statusLabels = {
                pending: Drupal.t("En attente de traitement"),
                processing: Drupal.t("Traitement en cours"),
                failed: Drupal.t("Échec du traitement"),
              };
              if (media.status && statusLabels[media.status]) {
                $item.append(
                  $("<div>", {
                    class: "media-status media-status--" + media.status,
                    text: statusLabels[media.status],
                  })
                );
              }

              if (config.can_delete) {
                const $deleteBtn = $("<button>", {
                  class: "button button--danger button--small",
                  text: Drupal.t("Delete"),
                }).on("click", function () {
                  if (
                    confirm(
                      Drupal.t("Are you sure you want to delete this media?")
                    )
                  ) {
                    const deleteUrl = config.delete_media_url.replace(
                      "__MEDIA_ID__",
                      media.id
                    );
                    $.ajax({
                      url: deleteUrl,
                      method: "POST", // POST instead of DELETE for compatibility
                      success: function () {
                        $item.remove();
                        if (typeof Drupal.announce === "function") {
                          Drupal.announce(Drupal.t("Media deleted"));
                        }
                      },
                      error: function (xhr) {
                        alert(Drupal.t("Error during deletion"));
                      },
                    });
                  }
                });
                $item.append($deleteBtn);
              }

              $gallery.append($item);
            });

            // Poll until the background worker has enriched everything
            // (thumbnail/EXIF available server-side).
            const stillProcessing = response.media.some(function (m) {
              return m.status === "pending" || m.status === "processing";
            });
            if (stillProcessing && !config._mediaDropPollTimer) {
              config._mediaDropPollTimer = setTimeout(function () {
                config._mediaDropPollTimer = null;
                self.loadUserMedia(config);
              }, 5000);
            }
          }
        },
      });
    },

    loadUserFolders: function (config, userName) {
      if (!userName) {
        return; // Cannot load folders without a user name.
      }
      let listFoldersUrl = config.list_folders_url;
      // Pass user_name for anonymous users who have it in localStorage.
      if (config.is_anonymous) {
        listFoldersUrl +=
          (listFoldersUrl.indexOf("?") === -1 ? "?" : "&") +
          "user_name=" +
          encodeURIComponent(userName);
      }

      $.ajax({
        url: listFoldersUrl,
        method: "GET",
        success: function (response) {
          if (response.folders && response.folders.length > 0) {
            const $select = $("#folder-select");
            response.folders.forEach(function (folder) {
              $select.append(
                $("<option>", {
                  value: folder.safe_name,
                  text: folder.name,
                })
              );
            });
          }
        },
        error: function (xhr) {
          console.error("Error loading user folders.");
        },
      });
    },
  };
})(jQuery, Drupal, drupalSettings, once);
